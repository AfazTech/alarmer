<?php

namespace App\Modules\Reporting\Application;

use App\Models\User;
use App\Modules\Identity\Application\Audit;
use Illuminate\Support\Facades\DB;

final class ContentRetention
{
    public function __construct(private Reports $reports, private Audit $audit) {}

    public function configure(User $actor, string $workspace, ?int $days): void
    {
        $this->reports->authorize($actor, $workspace);
        validator(['days' => $days], ['days' => 'nullable|integer|min:1|max:3650'])->validate();
        DB::transaction(function () use ($actor, $workspace, $days): void {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $this->reports->authorize($actor, $workspace);
            if ($days === null) {
                DB::table('content_retention_settings')->where('workspace_id', $workspace)->delete();
            } else {
                DB::table('content_retention_settings')->updateOrInsert(['workspace_id' => $workspace], ['content_days' => $days, 'updated_at' => now()]);
            }
            $this->audit->record($workspace, $actor->id, 'retention.content_configured', ['content_days' => $days]);
        }, 3);
    }

    /**
     * Content is removed only after all dependent work is terminal.
     * Keep IDs, hashes, watermarks, state, timings, receipts and audit metadata.
     */
    public function run(): array
    {
        $total = ['alerts' => 0, 'events' => 0];
        DB::table('content_retention_settings')->orderBy('workspace_id')->chunkById(50, function ($settings) use (&$total): void {
            foreach ($settings as $setting) {
                $counts = DB::transaction(function () use ($setting): array {
                    $workspace = $setting->workspace_id;
                    DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
                    $current = DB::table('content_retention_settings')->where('workspace_id', $workspace)->first();
                    if (! $current) {
                        return ['alerts' => 0, 'events' => 0];
                    }
                    $cutoff = now()->subDays($current->content_days);
                    $at = now();
                    $alerts = DB::table('alerts')->where('workspace_id', $workspace)->whereNull('content_pruned_at')
                        ->where(function ($q) use ($cutoff): void {
                            $q->where(fn ($v) => $v->where('state', 'resolved')->where('resolved_at', '<', $cutoff))
                                ->orWhere(fn ($v) => $v->where('state', 'expired')->where('expired_at', '<', $cutoff));
                        })->whereNotExists(function ($q): void {
                            $q->selectRaw('1')->from('alert_identities as i')->whereColumn('i.workspace_id', 'alerts.workspace_id')->whereColumn('i.active_alert_id', 'alerts.id');
                        })->whereNotExists(function ($q): void {
                            $q->selectRaw('1')->from('deliveries as d')->whereColumn('d.workspace_id', 'alerts.workspace_id')->whereColumn('d.alert_id', 'alerts.id')
                                ->whereNotIn('d.state', ['accepted', 'permanent_failure', 'cancelled', 'unknown']);
                        })->whereNotExists(function ($q): void {
                            $q->selectRaw('1')->from('policy_decisions as p')->whereColumn('p.workspace_id', 'alerts.workspace_id')->whereColumn('p.alert_id', 'alerts.id')->where('p.state', 'pending');
                        })->orderBy('id')->limit(50)->pluck('id');

                    if ($alerts->isNotEmpty()) {
                        DB::table('deliveries')->where('workspace_id', $workspace)->whereIn('alert_id', $alerts)->update(['payload' => '{}']);
                        DB::table('policy_decisions')->where('workspace_id', $workspace)->whereIn('alert_id', $alerts)->update(['event' => '{}']);
                        DB::table('alerts')->where('workspace_id', $workspace)->whereIn('id', $alerts)->update(['title' => '[Content expired]', 'content_pruned_at' => $at]);
                    }
                    $events = DB::table('ingress_events')->where('workspace_id', $workspace)->where('state', 'normalized')->whereNull('content_pruned_at')->where('received_at', '<', $cutoff)
                        ->whereNotExists(function ($q): void {
                            $q->selectRaw('1')->from('outbox_messages as o')->whereColumn('o.workspace_id', 'ingress_events.workspace_id')->whereColumn('o.event_id', 'ingress_events.id')->whereNull('o.completed_at');
                        })->whereNotExists(function ($q): void {
                            $q->selectRaw('1')->from('alert_timeline as t')->join('alerts as a', function ($join): void {
                                $join->on('a.workspace_id', '=', 't.workspace_id')->on('a.id', '=', 't.alert_id');
                            })->whereColumn('t.workspace_id', 'ingress_events.workspace_id')->whereColumn('t.event_id', 'ingress_events.id')->whereNull('a.content_pruned_at');
                        })->orderBy('id')->limit(500)->pluck('id');
                    $removed = DB::table('ingress_events')->where('workspace_id', $workspace)->whereIn('id', $events)->update(['canonical' => '{}', 'raw_encrypted' => null, 'content_pruned_at' => $at]);
                    $counts = ['alerts' => $alerts->count(), 'events' => $removed];
                    if (array_sum($counts) > 0) {
                        $this->audit->record($workspace, null, 'retention.content_pruned', $counts);
                    }

                    return $counts;
                }, 3);
                foreach ($counts as $kind => $number) {
                    $total[$kind] += $number;
                }
            }
        }, column: 'workspace_id');

        return $total;
    }
}
