<?php

namespace App\Modules\Delivery\Application;

use App\Modules\Delivery\Infrastructure\SendDelivery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Throwable;

final class DeliveryRelay
{
    public function run(): int
    {
        $rows = DB::table('deliveries')->where(function ($q): void {
            $q->where(function ($due): void {
                $due->whereIn('state', ['queued', 'retryable_failure'])->where('due_at', '<=', now())->where(fn ($lease) => $lease->whereNull('lease_until')->orWhere('lease_until', '<=', now()));
            })->orWhere(fn ($sending) => $sending->where('state', 'sending')->where('lease_until', '<=', now()));
        })->orderByDesc('priority')->orderBy('due_at')->orderBy('id')->limit(100)->get(['workspace_id', 'id']);
        $count = 0;
        foreach ($rows as $row) {
            $claimed = DB::table('deliveries')->where('workspace_id', $row->workspace_id)->where('id', $row->id)->whereIn('state', ['queued', 'retryable_failure'])->where('due_at', '<=', now())->where(fn ($lease) => $lease->whereNull('lease_until')->orWhere('lease_until', '<=', now()))->update(['lease_until' => now()->addSeconds(30)]);
            if (! $claimed && ! DB::table('deliveries')->where('workspace_id', $row->workspace_id)->where('id', $row->id)->where('state', 'sending')->where('lease_until', '<=', now())->exists()) {
                continue;
            }
            try {
                $channel = DB::table('deliveries as d')->join('destinations as t', function ($join): void {
                    $join->on('d.workspace_id', '=', 't.workspace_id')->on('d.destination_id', '=', 't.id');
                })->where('d.workspace_id', $row->workspace_id)->where('d.id', $row->id)->value('t.channel');
                Queue::push(new SendDelivery($row->workspace_id, $row->id), '', in_array($channel, ['sms', 'call', 'push'], true) ? 'delivery-gateway' : 'delivery');
                $count++;
            } catch (Throwable) {
                // A lost enqueue is recovered by the next expired lease.
            }
        }

        return $count;
    }
}
