<?php

namespace App\Modules\Delivery\Application;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DeliveryPlan
{
    public function create(string $workspace, string $alert, array $event, array $definition): void
    {
        foreach ($definition['nodes'][0]['destinations'] as $destination) {
            DB::table('deliveries')->insert([
                'id' => (string) Str::ulid(), 'workspace_id' => $workspace, 'alert_id' => $alert,
                'destination_id' => $destination, 'state' => 'queued',
                'payload' => json_encode(['alert_id' => $alert, 'event' => $event], JSON_THROW_ON_ERROR),
                'max_attempts' => $definition['retry']['max_attempts'], 'backoff_seconds' => $definition['retry']['backoff_seconds'],
                'due_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function cancel(string $workspace, string $alert): void
    {
        DB::table('deliveries')->where('workspace_id', $workspace)->where('alert_id', $alert)->whereIn('state', ['queued', 'retryable_failure'])->update(['state' => 'cancelled', 'lease_until' => null, 'updated_at' => now()]);
    }
}
