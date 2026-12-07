<?php

namespace App\Modules\Ingestion\Infrastructure;

use App\Modules\Alerts\Application\EvaluateEvent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;

final class NormalizeEvent implements ShouldQueue
{
    public function __construct(public string $workspace, public string $messageId) {}

    public function handle(): void
    {
        DB::transaction(function (): void {
            $message = DB::table('outbox_messages')->where('workspace_id', $this->workspace)->where('id', $this->messageId)->where('kind', 'ingress.normalize')->lockForUpdate()->first();
            if (! $message || $message->completed_at !== null) {
                return;
            }
            $event = DB::table('ingress_events')->where('workspace_id', $this->workspace)->where('id', $message->event_id)->lockForUpdate()->first();
            if (! $event) {
                throw new \LogicException('Missing scoped ingress event.');
            }
            if ($event->state === 'accepted') {
                app(EvaluateEvent::class)->execute($this->workspace, $event->source_id, $event->id, json_decode($event->canonical, true, flags: JSON_THROW_ON_ERROR));
                DB::table('ingress_events')->where('workspace_id', $this->workspace)->where('id', $event->id)->update(['state' => 'normalized', 'normalized_at' => now()]);
            }
            DB::table('outbox_messages')->where('workspace_id', $this->workspace)->where('id', $this->messageId)->update(['completed_at' => now()]);
        }, 3);
    }
}
