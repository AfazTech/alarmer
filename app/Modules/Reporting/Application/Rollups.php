<?php

namespace App\Modules\Reporting\Application;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class Rollups
{
    public function __construct(private Reports $reports) {}

    public function list(string $workspace, Carbon $from, Carbon $to): array
    {
        return DB::table('report_rollups')->where('workspace_id', $workspace)->where('day', '>=', $from->toDateString())->where('day', '<', $to->toDateString())
            ->orderBy('day')->get(['day', 'summary', 'generated_at'])->map(fn ($row) => [
                'day' => $row->day, 'generated_at' => $row->generated_at, 'summary' => json_decode($row->summary, true, flags: JSON_THROW_ON_ERROR),
            ])->all();
    }

    public function refresh(string $workspace, Carbon $from, Carbon $to): int
    {
        abort_unless($from->lt($to) && $from->diffInDays($to) <= 31 && $to->lte(now()->utc()->startOfDay()), 422, 'Refresh 1-31 completed UTC days.');
        $days = 0;
        for ($day = $from->copy(); $day->lt($to); $day->addDay()) {
            DB::transaction(function () use ($workspace, $day): void {
                // A consistent cohort snapshot, serialized with state-changing operations.
                abort_unless(DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first(), 404);
                $summary = $this->reports->summary($workspace, $day, $day->copy()->addDay());
                $summary = array_intersect_key($summary, array_flip(['alerts', 'severities', 'deliveries', 'attempts', 'receipts', 'storm_suppressed', 'mtta', 'mttr']));
                DB::table('report_rollups')->updateOrInsert(['workspace_id' => $workspace, 'day' => $day->toDateString()], [
                    'summary' => json_encode($summary, JSON_THROW_ON_ERROR),
                    'generated_at' => now(),
                ]);
            }, 3);
            $days++;
        }

        return $days;
    }

    public function daily(): void
    {
        $to = now()->utc()->startOfDay();
        DB::table('workspaces')->orderBy('id')->chunkById(50, function ($rows) use ($to): void {
            foreach ($rows as $row) {
                $this->refresh($row->id, $to->copy()->subDay(), $to);
            }
        });
    }
}
