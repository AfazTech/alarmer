<?php

namespace App\Modules\Ingestion\Application;

use App\Modules\Ingestion\Infrastructure\NormalizeEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Throwable;

final class OutboxRelay
{
    public function run(): int
    {
        $ids = DB::table('outbox_messages')->where('kind', 'ingress.normalize')->whereNull('completed_at')->where('available_at', '<=', now())->orderBy('available_at')->limit(100)->pluck('id');
        $count = 0;
        foreach ($ids as $id) {
            $message = DB::transaction(function () use ($id) {
                $row = DB::table('outbox_messages')->where('id', $id)->whereNull('completed_at')->where('available_at', '<=', now())->lockForUpdate()->first();
                if ($row) {
                    DB::table('outbox_messages')->where('id', $id)->where('workspace_id', $row->workspace_id)->update([
                        'available_at' => now()->addSeconds(min(300, 30 * (2 ** min(4, $row->dispatch_count)))),
                        'dispatch_count' => $row->dispatch_count + 1,
                    ]);
                }

                return $row;
            }, 3);
            if (! $message) {
                continue;
            }
            try {
                Queue::push(new NormalizeEvent($message->workspace_id, $message->id), '', 'ingestion');
                $count++;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $count;
    }
}
