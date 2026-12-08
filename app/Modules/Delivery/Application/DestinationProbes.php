<?php

namespace App\Modules\Delivery\Application;

use App\Models\User;
use App\Modules\Delivery\Domain\Outcome;
use App\Modules\Delivery\Domain\Provider;
use App\Modules\Delivery\Infrastructure\SendProbe;
use App\Modules\Identity\Application\Audit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Throwable;

final class DestinationProbes
{
    public function __construct(private ProviderInstances $access, private Audit $audit, private Provider $provider) {}

    public function issue(User $actor, string $workspace, string $destination): string
    {
        return DB::transaction(function () use ($actor, $workspace, $destination): string {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $this->access->authorize($actor, $workspace);
            $row = DB::table('destinations')->where('workspace_id', $workspace)->where('id', $destination)->first();
            abort_unless($row && $row->enabled, 404);
            $recent = DB::table('destination_probes')->where('workspace_id', $workspace)->where('created_at', '>', now()->subMinute());
            abort_if((clone $recent)->where('destination_id', $row->id)->exists() || $recent->count() >= 20, 429);
            $id = (string) Str::ulid();
            $code = str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
            DB::table('destination_probes')->where('workspace_id', $workspace)->where('destination_id', $row->id)->whereIn('state', ['queued', 'accepted'])->update(['state' => 'superseded', 'challenge_encrypted' => null, 'challenge_hash' => null, 'lease_until' => null, 'updated_at' => now()]);
            DB::table('destination_probes')->insert(['id' => $id, 'workspace_id' => $workspace, 'destination_id' => $row->id, 'state' => 'queued', 'challenge_encrypted' => Crypt::encryptString($code), 'challenge_hash' => self::hash($id, $code), 'expires_at' => now()->addMinutes(10), 'created_at' => now(), 'updated_at' => now()]);
            $this->audit->record($workspace, $actor->id, 'destination.probe_requested', ['destination_id' => $row->id, 'probe_id' => $id]);

            return $id;
        }, 3);
    }

    public function relay(): int
    {
        DB::table('destination_probes')->whereIn('state', ['queued', 'accepted'])->where('expires_at', '<=', now())->update(['state' => 'expired', 'challenge_encrypted' => null, 'challenge_hash' => null, 'lease_until' => null, 'updated_at' => now()]);
        DB::table('destination_probes')->where('state', 'sending')->where('lease_until', '<=', now())->update(['state' => 'unknown', 'challenge_encrypted' => null, 'challenge_hash' => null, 'lease_until' => null, 'updated_at' => now()]);
        $rows = DB::table('destination_probes')->where('state', 'queued')->where('expires_at', '>', now())->where(fn ($q) => $q->whereNull('lease_until')->orWhere('lease_until', '<=', now()))->orderBy('created_at')->limit(50)->get();
        $count = 0;
        foreach ($rows as $row) {
            $claimed = DB::table('destination_probes')->where('workspace_id', $row->workspace_id)->where('id', $row->id)->where('state', 'queued')->where('expires_at', '>', now())->where(fn ($q) => $q->whereNull('lease_until')->orWhere('lease_until', '<=', now()))->update(['lease_until' => now()->addSeconds(30)]);
            if ($claimed) {
                try {
                    $channel = DB::table('destinations')->where('workspace_id', $row->workspace_id)->where('id', $row->destination_id)->value('channel');
                    Queue::push(new SendProbe($row->workspace_id, $row->id), '', in_array($channel, ['sms', 'call', 'push'], true) ? 'delivery-gateway' : 'delivery');
                    $count++;
                } catch (Throwable) {
                    // Lease expires and a lost enqueue can be recovered.
                }
            }
        }

        return $count;
    }

    public function send(string $workspace, string $id): void
    {
        $claim = DB::transaction(function () use ($workspace, $id): ?array {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $probe = DB::table('destination_probes')->where('workspace_id', $workspace)->where('id', $id)->where('state', 'queued')->where('expires_at', '>', now())->lockForUpdate()->first();
            if (! $probe) {
                return null;
            }
            $destination = DB::table('destinations')->where('workspace_id', $workspace)->where('id', $probe->destination_id)->lockForUpdate()->first();
            $instance = $destination?->provider_instance_id ? DB::table('provider_instances')->where('workspace_id', $workspace)->where('id', $destination->provider_instance_id)->where('channel', $destination->channel)->lockForUpdate()->first() : null;
            if (! $destination || ! $destination->enabled || ($destination->provider_instance_id && (! $instance || ! $instance->enabled || ! ManagedProfiles::active($instance)))) {
                $this->finish($workspace, $id, 'permanent_failure', 'queued');

                return null;
            }
            $next = now();
            foreach ([$destination->next_send_at, $instance?->next_send_at] as $at) {
                if ($at && Carbon::parse($at)->gt($next)) {
                    $next = Carbon::parse($at);
                }
            }
            if ($next->gt(now())) {
                DB::table('destination_probes')->where('workspace_id', $workspace)->where('id', $id)->update(['lease_until' => $next]);

                return null;
            }
            try {
                $config = json_decode(Crypt::decryptString($destination->configuration), true, flags: JSON_THROW_ON_ERROR);
                if ($instance) {
                    $config = ProviderInstances::decrypt($instance) + $config;
                }
                $code = Crypt::decryptString($probe->challenge_encrypted);
            } catch (Throwable) {
                $this->finish($workspace, $id, 'permanent_failure', 'queued');

                return null;
            }
            if ($instance && ($managedDue = ManagedProfiles::reserve($instance))) {
                DB::table('destination_probes')->where('workspace_id', $workspace)->where('id', $id)->update(['lease_until' => $managedDue]);

                return null;
            }
            DB::table('destinations')->where('workspace_id', $workspace)->where('id', $destination->id)->update(['next_send_at' => now()->addSeconds($destination->interval_seconds)]);
            if ($instance) {
                DB::table('provider_instances')->where('workspace_id', $workspace)->where('id', $instance->id)->update(['next_send_at' => now()->addSeconds($instance->interval_seconds)]);
            }
            DB::table('destination_probes')->where('workspace_id', $workspace)->where('id', $id)->update(['state' => 'sending', 'provider_revision' => $instance?->revision, 'challenge_encrypted' => null, 'lease_until' => now()->addSeconds(120), 'updated_at' => now()]);

            return [$destination->channel, $config, $code];
        }, 3);
        if (! $claim) {
            return;
        }
        [$channel, $config, $code] = $claim;
        try {
            $outcome = $this->provider->send($channel, $config, ['alert_id' => 'test-'.$id, 'event' => ['title' => 'Alarmer verification test', 'severity' => 'info', 'message' => 'Verification code: '.$code]], 'probe:'.$id);
        } catch (Throwable) {
            $outcome = new Outcome('unknown');
        }
        $this->finish($workspace, $id, $outcome->state, 'sending');
    }

    private function finish(string $workspace, string $id, string $state, string $expected): void
    {
        DB::table('destination_probes')->where('workspace_id', $workspace)->where('id', $id)->where('state', $expected)->update(['state' => $state, 'lease_until' => null, 'challenge_encrypted' => null, ...($state === 'accepted' ? [] : ['challenge_hash' => null]), 'updated_at' => now()]);
    }

    public function confirm(User $actor, string $workspace, string $destination, string $code): bool
    {
        return DB::transaction(function () use ($actor, $workspace, $destination, $code): bool {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $this->access->authorize($actor, $workspace);
            $row = DB::table('destinations')->where('workspace_id', $workspace)->where('id', $destination)->first();
            abort_unless($row && $row->enabled, 404);
            $probe = DB::table('destination_probes')->where('workspace_id', $workspace)->where('destination_id', $row->id)->orderByDesc('created_at')->orderByDesc('id')->lockForUpdate()->first();
            abort_unless($probe && $probe->state === 'accepted' && Carbon::parse($probe->expires_at)->gt(now()) && $probe->failed_checks < 5, 422, 'No active verification challenge.');
            $instance = $row->provider_instance_id ? DB::table('provider_instances')->where('workspace_id', $workspace)->where('id', $row->provider_instance_id)->first() : null;
            abort_if($row->provider_instance_id && (! $instance || ! $instance->enabled || ! ManagedProfiles::active($instance)), 409, 'Provider disabled.');
            $revision = $instance?->revision;
            abort_unless((string) $revision === (string) $probe->provider_revision, 409, 'Provider configuration changed.');
            if (! hash_equals($probe->challenge_hash, self::hash($probe->id, $code))) {
                $checks = $probe->failed_checks + 1;
                DB::table('destination_probes')->where('workspace_id', $workspace)->where('id', $probe->id)->update(['failed_checks' => $checks, ...($checks >= 5 ? ['state' => 'locked', 'challenge_hash' => null] : []), 'updated_at' => now()]);

                return false;
            }
            DB::table('destination_probes')->where('workspace_id', $workspace)->where('id', $probe->id)->update(['state' => 'verified', 'challenge_hash' => null, 'updated_at' => now()]);
            DB::table('destinations')->where('workspace_id', $workspace)->where('id', $row->id)->update(['verified_at' => now(), 'verified_provider_revision' => $revision]);
            $this->audit->record($workspace, $actor->id, 'destination.verified', ['destination_id' => $row->id, 'probe_id' => $probe->id]);

            return true;
        }, 3);
    }

    private static function hash(string $id, string $code): string
    {
        return hash_hmac('sha256', $id.':'.$code, (string) config('app.key'));
    }
}
