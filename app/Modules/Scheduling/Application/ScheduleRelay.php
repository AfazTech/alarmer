<?php

namespace App\Modules\Scheduling\Application;

use App\Modules\Ingestion\Application\AcceptEvent;
use App\Modules\Ingestion\Domain\CanonicalEvent;
use App\Modules\Scheduling\Domain\ScheduleClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class ScheduleRelay
{
    public function __construct(private AcceptEvent $ingress) {}

    public function run(): int
    {
        $now = ScheduleClock::utc(now());
        $rows = DB::table('schedules')->where('enabled', true)->where('next_at', '<=', $now)->orderBy('next_at')->orderBy('id')->limit(100)->get(['id', 'workspace_id']);
        $count = 0;
        foreach ($rows as $item) {
            try {
                $count += DB::transaction(function () use ($item, $now): int {
                    DB::table('workspaces')->where('id', $item->workspace_id)->lockForUpdate()->first();
                    $row = DB::table('schedules')->where('workspace_id', $item->workspace_id)->where('id', $item->id)->lockForUpdate()->first();
                    if (! $row || ! $row->enabled || ! $row->next_at || $row->next_at > $now) {
                        return 0;
                    }
                    $source = DB::table('sources')->where('workspace_id', $row->workspace_id)->where('id', $row->source_id)->lockForUpdate()->first();
                    if (! $source || ! $source->enabled || $source->transport !== 'schedule') {
                        return 0;
                    }
                    $scheduled = ScheduleClock::date($row->next_at);
                    $current = ScheduleClock::date($now);
                    $missed = $current->getTimestamp() - $scheduled->getTimestamp() >= 60;
                    $skip = $missed && $row->missed_policy === 'skip';
                    $eventId = null;
                    if (! $skip) {
                        $identity = 'schedule:'.$row->id.':'.$scheduled->format('Ymd\THis\Z');
                        $payload = json_decode($row->event, true, flags: JSON_THROW_ON_ERROR) + [
                            'event_id' => $identity, 'external_alert_id' => $identity,
                            'occurred_at' => $scheduled->format('Y-m-d\TH:i:s\Z'), 'resource' => $row->name,
                        ];
                        $result = $this->ingress->acceptScheduled($row->workspace_id, $source->id, CanonicalEvent::stableJson($payload));
                        $eventId = $result['id'];
                    }
                    $definition = json_decode($row->definition, true, flags: JSON_THROW_ON_ERROR);
                    $after = $skip ? $current : $scheduled;
                    if ($skip && $row->kind === 'interval') {
                        $steps = intdiv($current->getTimestamp() - $scheduled->getTimestamp(), $definition['seconds']);
                        $after = $scheduled->modify('+'.($steps * $definition['seconds']).' seconds');
                    }
                    $next = ScheduleClock::next($row->kind, $definition, $row->timezone, $after);
                    DB::table('schedule_occurrences')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $row->workspace_id, 'schedule_id' => $row->id, 'scheduled_at' => $row->next_at, 'state' => $skip ? 'skipped' : 'emitted', 'event_id' => $eventId, 'created_at' => now()]);
                    DB::table('schedules')->where('workspace_id', $row->workspace_id)->where('id', $row->id)->update(['next_at' => $next, 'enabled' => $next !== null, 'updated_at' => now()]);

                    return $skip ? 0 : 1;
                }, 3);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $count;
    }
}
