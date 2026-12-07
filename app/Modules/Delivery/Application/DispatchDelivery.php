<?php

namespace App\Modules\Delivery\Application;

use App\Modules\Alerts\Application\ExpireAlerts;
use App\Modules\Alerts\Application\Timeline;
use App\Modules\Delivery\Domain\Outcome;
use App\Modules\Delivery\Domain\Provider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class DispatchDelivery
{
    public function __construct(private Provider $provider, private Timeline $timeline) {}

    public function run(string $workspace, string $id): void
    {
        $claim = DB::transaction(function () use ($workspace, $id): ?array {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $delivery = DB::table('deliveries')->where('workspace_id', $workspace)->where('id', $id)->lockForUpdate()->first();
            if (! $delivery) {
                return null;
            }
            if ($delivery->state === 'sending') {
                if ($delivery->lease_until && Carbon::parse($delivery->lease_until)->lte(now())) {
                    DB::table('delivery_attempts')->where('workspace_id', $workspace)->where('delivery_id', $id)->where('number', $delivery->attempt_count)->where('state', 'sending')->update(['state' => 'unknown', 'error_code' => 'worker_lease_expired', 'finished_at' => now()]);
                    $this->state($workspace, $id, 'unknown');
                    $this->timeline->record($workspace, $delivery->alert_id, 'delivery.unknown', details: ['delivery_id' => $id, 'reason' => 'worker_lease_expired']);
                }

                return null;
            }
            if (! in_array($delivery->state, ['queued', 'retryable_failure'], true) || Carbon::parse($delivery->due_at)->gt(now())) {
                return null;
            }
            $alert = DB::table('alerts')->where('workspace_id', $workspace)->where('id', $delivery->alert_id)->first();
            if ($alert && app(ExpireAlerts::class)->expire($workspace, $alert->id)) {
                return null;
            }
            $destination = DB::table('destinations')->where('workspace_id', $workspace)->where('id', $delivery->destination_id)->lockForUpdate()->first();
            if (! $alert || $alert->state !== 'active' || ! $destination || ! $destination->enabled) {
                $this->state($workspace, $id, 'cancelled');
                $this->timeline->record($workspace, $delivery->alert_id, 'delivery.cancelled', details: ['delivery_id' => $id]);

                return null;
            }
            if ($delivery->stop_on_ack && $alert->acknowledged_at) {
                $this->state($workspace, $id, 'cancelled');
                $this->timeline->record($workspace, $delivery->alert_id, 'delivery.cancelled', details: ['delivery_id' => $id, 'reason' => 'acknowledged']);

                return null;
            }
            if ($delivery->respect_silence && $alert->silenced_until && Carbon::parse($alert->silenced_until)->gt(now())) {
                DB::table('deliveries')->where('workspace_id', $workspace)->where('id', $id)->update(['lease_until' => $alert->silenced_until]);

                return null;
            }
            if ($delivery->respect_silence) {
                $maintenance = DB::table('maintenance_windows')->where('workspace_id', $workspace)->where('enabled', true)->where('starts_at', '<=', now())->where('ends_at', '>', now())->max('ends_at');
                if ($maintenance) {
                    DB::table('deliveries')->where('workspace_id', $workspace)->where('id', $id)->update(['lease_until' => $maintenance]);

                    return null;
                }
            }
            if ($destination->next_send_at && Carbon::parse($destination->next_send_at)->gt(now())) {
                DB::table('deliveries')->where('workspace_id', $workspace)->where('id', $id)->update(['due_at' => $destination->next_send_at, 'lease_until' => null]);

                return null;
            }
            $number = $delivery->attempt_count + 1;
            DB::table('destinations')->where('workspace_id', $workspace)->where('id', $destination->id)->update(['next_send_at' => now()->addSeconds($destination->interval_seconds)]);
            DB::table('deliveries')->where('workspace_id', $workspace)->where('id', $id)->update(['state' => 'sending', 'attempt_count' => $number, 'lease_until' => now()->addSeconds(120), 'updated_at' => now()]);
            DB::table('delivery_attempts')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $workspace, 'delivery_id' => $id, 'number' => $number, 'state' => 'sending', 'started_at' => now()]);
            $this->timeline->record($workspace, $delivery->alert_id, 'delivery.sending', details: ['delivery_id' => $id, 'attempt' => $number]);

            return [$delivery, $destination, $number];
        }, 3);
        if ($claim === null) {
            return;
        }
        [$delivery, $destination, $number] = $claim;
        try {
            $config = json_decode(Crypt::decryptString($destination->configuration), true, flags: JSON_THROW_ON_ERROR);
            $payload = json_decode($delivery->payload, true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $this->finish($workspace, $delivery, $number, new Outcome('permanent_failure', 'invalid_configuration'));

            return;
        }
        try {
            $outcome = $this->provider->send($destination->channel, $config, $payload, $id);
        } catch (Throwable) {
            $outcome = new Outcome('unknown', 'provider_uncertain');
        }
        $this->finish($workspace, $delivery, $number, $outcome);
    }

    private function finish(string $workspace, object $delivery, int $number, Outcome $outcome): void
    {
        DB::transaction(function () use ($workspace, $delivery, $number, $outcome): void {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $current = DB::table('deliveries')->where('workspace_id', $workspace)->where('id', $delivery->id)->lockForUpdate()->first();
            if (! $current || $current->state !== 'sending' || (int) $current->attempt_count !== $number) {
                return;
            }
            DB::table('delivery_attempts')->where('workspace_id', $workspace)->where('delivery_id', $delivery->id)->where('number', $number)->update(['state' => $outcome->state, 'error_code' => $outcome->error, 'provider_id' => $outcome->providerId, 'finished_at' => now()]);
            $state = $outcome->state;
            $due = now();
            if ($state === 'retryable_failure') {
                $active = DB::table('alerts')->where('workspace_id', $workspace)->where('id', $delivery->alert_id)->where('state', 'active')->first();
                if (! $active || ($current->stop_on_ack && $active->acknowledged_at)) {
                    $state = 'cancelled';
                } elseif ($number >= $delivery->max_attempts) {
                    $state = 'permanent_failure';
                } else {
                    $due = now()->addSeconds(max(min(3600, $delivery->backoff_seconds * (2 ** ($number - 1))), min(86400, max(0, $outcome->retryAfter))));
                }
            }
            DB::table('deliveries')->where('workspace_id', $workspace)->where('id', $delivery->id)->update(['state' => $state, 'due_at' => $due, 'lease_until' => null, 'updated_at' => now()]);
            if ($state === 'permanent_failure' && $current->fallback_destination_id) {
                $active = DB::table('alerts')->where('workspace_id', $workspace)->where('id', $current->alert_id)->where('state', 'active')->first();
                if ($active && ! ($current->stop_on_ack && $active->acknowledged_at) && ! app(ExpireAlerts::class)->expire($workspace, $active->id)) {
                    $fallbackId = (string) Str::ulid();
                    DB::table('deliveries')->insert([
                        'id' => $fallbackId, 'workspace_id' => $workspace, 'alert_id' => $current->alert_id,
                        'destination_id' => $current->fallback_destination_id, 'state' => 'queued',
                        'step_key' => 'fallback:'.$current->id, 'priority' => $current->priority,
                        'stop_on_ack' => $current->stop_on_ack, 'respect_silence' => $current->respect_silence,
                        'payload' => $current->payload, 'max_attempts' => $current->max_attempts, 'backoff_seconds' => $current->backoff_seconds,
                        'due_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $this->timeline->record($workspace, $current->alert_id, 'delivery.fallback', details: ['delivery_id' => $current->id, 'fallback_id' => $fallbackId]);
                }
            }
            $this->timeline->record($workspace, $delivery->alert_id, 'delivery.'.$state, details: ['delivery_id' => $delivery->id, 'attempt' => $number, 'error_code' => $outcome->error]);
        }, 3);
    }

    private function state(string $workspace, string $id, string $state): void
    {
        DB::table('deliveries')->where('workspace_id', $workspace)->where('id', $id)->update(['state' => $state, 'lease_until' => null, 'updated_at' => now()]);
    }
}
