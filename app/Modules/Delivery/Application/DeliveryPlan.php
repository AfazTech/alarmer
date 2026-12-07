<?php

namespace App\Modules\Delivery\Application;

use App\Modules\Rules\Domain\LinearPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DeliveryPlan
{
    public function create(string $workspace, string $alert, array $event, array $definition): void
    {
        $anchor = now();
        foreach (LinearPolicy::compile($definition) as $step) {
            DB::table('deliveries')->insert([
                'id' => (string) Str::ulid(), 'workspace_id' => $workspace, 'alert_id' => $alert,
                'destination_id' => $step['destination'], 'state' => 'queued',
                'priority' => $definition['priority'] ?? 0, 'fallback_destination_id' => $step['fallback'],
                'step_key' => $step['key'], 'stop_on_ack' => $step['stop_on_ack'], 'respect_silence' => $step['respect_silence'],
                'payload' => json_encode(['alert_id' => $alert, 'event' => $event], JSON_THROW_ON_ERROR),
                'max_attempts' => $definition['retry']['max_attempts'], 'backoff_seconds' => $definition['retry']['backoff_seconds'],
                'due_at' => $anchor->copy()->addSeconds($step['offset']), 'created_at' => $anchor, 'updated_at' => $anchor,
            ]);
        }
    }

    public function cancel(string $workspace, string $alert): void
    {
        DB::table('deliveries')->where('workspace_id', $workspace)->where('alert_id', $alert)->whereIn('state', ['queued', 'retryable_failure'])->update(['state' => 'cancelled', 'lease_until' => null, 'updated_at' => now()]);
    }

    public function stopAcknowledged(string $workspace, string $alert): int
    {
        return DB::table('deliveries')->where('workspace_id', $workspace)->where('alert_id', $alert)->where('stop_on_ack', true)->whereIn('state', ['queued', 'retryable_failure'])->update(['state' => 'cancelled', 'lease_until' => null, 'updated_at' => now()]);
    }
}
