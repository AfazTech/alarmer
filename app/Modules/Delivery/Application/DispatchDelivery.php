<?php

namespace App\Modules\Delivery\Application;

use App\Modules\Alerts\Application\ExpireAlerts;
use App\Modules\Alerts\Application\Timeline;
use App\Modules\Delivery\Domain\Outcome;
use App\Modules\Delivery\Domain\Provider;
use App\Modules\Templates\Domain\Renderer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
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
            if (! $alert || $alert->state !== ($delivery->phase === 'recovery' ? 'resolved' : 'active') || ! $destination || ! $destination->enabled) {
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
            $instance = null;
            if ($destination->provider_instance_id) {
                $instance = DB::table('provider_instances')->where('workspace_id', $workspace)->where('id', $destination->provider_instance_id)->where('channel', $destination->channel)->lockForUpdate()->first();
                if (! $instance || ! $instance->enabled || ! ManagedProfiles::active($instance)) {
                    DB::table('deliveries')->where('workspace_id', $workspace)->where('id', $id)->update(['lease_until' => now()->addSeconds(60)]);

                    return null;
                }
                if ($instance->next_send_at && Carbon::parse($instance->next_send_at)->gt(now())) {
                    DB::table('deliveries')->where('workspace_id', $workspace)->where('id', $id)->update(['lease_until' => $instance->next_send_at]);

                    return null;
                }
                if ($managedDue = ManagedProfiles::reserve($instance)) {
                    DB::table('deliveries')->where('workspace_id', $workspace)->where('id', $id)->update(['lease_until' => $managedDue]);

                    return null;
                }
                DB::table('provider_instances')->where('workspace_id', $workspace)->where('id', $instance->id)->update(['next_send_at' => now()->addSeconds($instance->interval_seconds)]);
            }
            $number = $delivery->attempt_count + 1;
            DB::table('destinations')->where('workspace_id', $workspace)->where('id', $destination->id)->update(['next_send_at' => now()->addSeconds($destination->interval_seconds)]);
            DB::table('deliveries')->where('workspace_id', $workspace)->where('id', $id)->update(['state' => 'sending', 'attempt_count' => $number, 'lease_until' => now()->addSeconds(120), 'updated_at' => now()]);
            DB::table('delivery_attempts')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $workspace, 'delivery_id' => $id, 'number' => $number, 'state' => 'sending', 'provider_instance_id' => $instance?->id, 'provider_revision' => $instance?->revision, 'started_at' => now()]);
            $this->timeline->record($workspace, $delivery->alert_id, 'delivery.sending', details: ['delivery_id' => $id, 'attempt' => $number]);

            $members = [[$delivery, $number, $alert]];
            if ($alert->group_id && $delivery->phase === 'firing' && ! str_starts_with($delivery->step_key, 'fallback:')) {
                $peers = DB::table('deliveries as d')->join('alerts as a', function ($join): void {
                    $join->on('d.workspace_id', '=', 'a.workspace_id')->on('d.alert_id', '=', 'a.id');
                })->where('d.workspace_id', $workspace)->where('a.group_id', $alert->group_id)
                    ->where('d.destination_id', $delivery->destination_id)->where('d.step_key', $delivery->step_key)
                    ->where('d.id', '!=', $id)->whereIn('d.state', ['queued', 'retryable_failure'])->where('d.due_at', '<=', now())
                    ->where('a.state', 'active')->orderBy('d.id')->limit(match ($destination->channel) {
                        'telegram', 'bale' => 14, 'sms', 'call', 'push' => 4, default => 49
                    })->select('d.*')->get();
                foreach ($peers as $peer) {
                    $member = DB::table('alerts')->where('workspace_id', $workspace)->where('id', $peer->alert_id)->first();
                    if (app(ExpireAlerts::class)->expire($workspace, $member->id)) {
                        continue;
                    }
                    if ($peer->stop_on_ack && $member->acknowledged_at) {
                        $this->state($workspace, $peer->id, 'cancelled');

                        continue;
                    }
                    if ($peer->respect_silence && $member->silenced_until && Carbon::parse($member->silenced_until)->gt(now())) {
                        continue;
                    }
                    $n = $peer->attempt_count + 1;
                    DB::table('deliveries')->where('workspace_id', $workspace)->where('id', $peer->id)->update(['state' => 'sending', 'attempt_count' => $n, 'lease_until' => now()->addSeconds(120), 'updated_at' => now()]);
                    DB::table('delivery_attempts')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $workspace, 'delivery_id' => $peer->id, 'number' => $n, 'state' => 'sending', 'provider_instance_id' => $instance?->id, 'provider_revision' => $instance?->revision, 'started_at' => now()]);
                    $this->timeline->record($workspace, $peer->alert_id, 'delivery.sending', details: ['delivery_id' => $peer->id, 'attempt' => $n]);
                    $members[] = [$peer, $n, $member];
                }
            }
            $batch = $id;
            if ($alert->group_id && $delivery->phase === 'firing' && ! str_starts_with($delivery->step_key, 'fallback:')) {
                $ids = array_map(fn ($member) => $member[0]->id, $members);
                sort($ids, SORT_STRING);
                $batch = 'group:'.hash('sha256', implode(':', $ids));
                foreach ($members as [$memberDelivery, $attempt]) {
                    DB::table('delivery_attempts')->where('workspace_id', $workspace)->where('delivery_id', $memberDelivery->id)->where('number', $attempt)->update(['batch_key' => $batch]);
                }
            }

            return [$delivery, $destination, $number, $members, $batch, $instance];
        }, 3);
        if ($claim === null) {
            return;
        }
        [$delivery, $destination, $number, $members, $batch, $instance] = $claim;
        try {
            $config = json_decode(Crypt::decryptString($destination->configuration), true, flags: JSON_THROW_ON_ERROR);
            if ($instance) {
                $config = ProviderInstances::decrypt($instance) + $config;
            }
            $payload = json_decode($delivery->payload, true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $this->finishBatch($workspace, $members, new Outcome('permanent_failure', 'invalid_configuration'));

            return;
        }
        if (str_starts_with($batch, 'group:')) {
            $payload['group'] = [
                'id' => $members[0][2]->group_id,
                'count' => count($members),
                'members' => array_map(fn ($member) => ['alert_id' => $member[2]->id, 'title' => mb_substr($member[2]->title, 0, 160), 'severity' => $member[2]->severity, 'occurrences' => $member[2]->occurrences], $members),
            ];
        }
        if (isset($payload['template'])) {
            $template = $payload['template'];
            unset($payload['template']);
            $primary = $members[0][2];
            $context = $payload + [
                'alert' => ['id' => $primary->id, 'state' => $primary->state, 'severity' => $primary->severity, 'occurrences' => $primary->occurrences, 'acknowledged' => $primary->acknowledged_at !== null],
                'delivery' => ['id' => $batch],
            ];
            try {
                $rendered = Renderer::render($template, $destination->channel, $context);
                if ($rendered !== null) {
                    $payload['rendered'] = $rendered;
                }
            } catch (Throwable) {
                $this->finishBatch($workspace, $members, new Outcome('permanent_failure', 'template_invalid_output'));

                return;
            }
        }
        if (($payload['interactive'] ?? false) && count($members) === 1 && $delivery->phase === 'firing' && in_array($destination->channel, ['telegram', 'bale', 'email'], true)) {
            $payload['action_url'] = URL::temporarySignedRoute('alerts.ack-link', now()->addDay(), ['workspace' => $workspace, 'alert' => $delivery->alert_id, 'nonce' => bin2hex(random_bytes(16))]);
        }
        unset($payload['interactive']);
        try {
            $outcome = $this->provider->send($destination->channel, $config, $payload, $batch);
        } catch (Throwable) {
            $outcome = new Outcome('unknown', 'provider_uncertain');
        }
        $this->finishBatch($workspace, $members, $outcome);
    }

    private function finishBatch(string $workspace, array $members, Outcome $outcome): void
    {
        DB::transaction(function () use ($workspace, $members, $outcome): void {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            foreach ($members as [$delivery, $number]) {
                $this->finish($workspace, $delivery, $number, $outcome);
            }
        }, 3);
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
                $active = DB::table('alerts')->where('workspace_id', $workspace)->where('id', $delivery->alert_id)->where('state', $current->phase === 'recovery' ? 'resolved' : 'active')->first();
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
