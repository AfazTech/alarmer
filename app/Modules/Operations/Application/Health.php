<?php

namespace App\Modules\Operations\Application;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

final class Health
{
    public const TASKS = ['ingress', 'delivery', 'schedules', 'expiry', 'policy', 'probes'];

    public static function record(string $task): void
    {
        if (! in_array($task, self::TASKS, true)) {
            throw new \LogicException('Unknown heartbeat.');
        }
        // Redis is shared between scheduler replicas. No workspace payload is stored.
        Redis::connection()->setex('alarmer:heartbeat:'.$task, 600, (string) now()->getTimestamp());
    }

    public function status(): array
    {
        $tasks = [];
        try {
            DB::select('SELECT 1');
            Redis::connection()->ping();
            foreach (self::TASKS as $task) {
                $stamp = Redis::connection()->get('alarmer:heartbeat:'.$task);
                $age = is_numeric($stamp) ? now()->getTimestamp() - (int) $stamp : null;
                $tasks[$task] = ['age_seconds' => $age, 'healthy' => $age !== null && $age >= 0 && $age <= 90];
            }

            return ['healthy' => ! in_array(false, array_column($tasks, 'healthy'), true), 'infrastructure' => true, 'tasks' => $tasks];
        } catch (Throwable) {
            return ['healthy' => false, 'infrastructure' => false, 'tasks' => []];
        }
    }

    public function metrics(): array
    {
        $status = $this->status();
        if (! $status['infrastructure']) {
            return $status;
        }
        $oldest = fn ($value) => $value === null ? null : max(0, now()->getTimestamp() - Carbon::parse($value, 'UTC')->getTimestamp());
        $ingress = DB::table('outbox_messages')->whereNull('completed_at');
        $delivery = DB::table('deliveries')->whereIn('state', ['queued', 'retryable_failure'])->where('due_at', '<=', now());
        $sending = DB::table('deliveries')->where('state', 'sending')->where('lease_until', '<=', now());

        return $status + [
            'outbox_pending' => (clone $ingress)->count(),
            'outbox_oldest_available_age_seconds' => $oldest((clone $ingress)->min('available_at')),
            'deliveries_due' => (clone $delivery)->count(),
            'deliveries_oldest_due_age_seconds' => $oldest((clone $delivery)->min('due_at')),
            'expired_sending_leases' => $sending->count(),
            'unknown_deliveries' => DB::table('deliveries')->where('state', 'unknown')->count(),
            'failed_queue_jobs' => DB::table('failed_jobs')->count(),
        ];
    }
}
