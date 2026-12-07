<?php

namespace App\Modules\Rules\Application;

use App\Modules\Alerts\Application\ExpireAlerts;
use App\Modules\Alerts\Application\Timeline;
use App\Modules\Rules\Domain\Conditions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class PolicyRelay
{
    public function __construct(private Timeline $timeline) {}

    public function run(): int
    {
        $rows = DB::table('policy_decisions')->where('state', 'pending')->where('due_at', '<=', now())->orderBy('due_at')->orderBy('id')->limit(100)->get(['workspace_id', 'alert_id', 'id']);
        $count = 0;
        foreach ($rows as $item) {
            $count += DB::transaction(function () use ($item): int {
                DB::table('workspaces')->where('id', $item->workspace_id)->lockForUpdate()->first();
                $workspace = $item->workspace_id;
                $alert = DB::table('alerts')->where('workspace_id', $workspace)->where('id', $item->alert_id)->first();
                if (! $alert || $alert->state !== 'active' || app(ExpireAlerts::class)->expire($workspace, $alert->id)) {
                    return 0;
                }
                $query = DB::table('policy_decisions')->where('workspace_id', $workspace)->where('alert_id', $alert->id);
                $row = (clone $query)->where('id', $item->id)->where('state', 'pending')->where('due_at', '<=', now())->first();
                if (! $row) {
                    return 0;
                }
                $states = (clone $query)->pluck('state', 'decision_key')->all();
                $ready = self::guardState(json_decode($row->guards, true, flags: JSON_THROW_ON_ERROR), $states);
                if ($ready === 'pending') {
                    return 0;
                }
                $event = json_decode($row->event, true, flags: JSON_THROW_ON_ERROR);
                $event['alert'] = ['acknowledged' => $alert->acknowledged_at !== null, 'silenced' => $alert->silenced_until !== null && Carbon::parse($alert->silenced_until)->gt(now()), 'state' => $alert->state, 'severity' => $alert->severity, 'occurrences' => (int) $alert->occurrences];
                $state = $ready === 'cancelled' ? 'cancelled' : (Conditions::matches(json_decode($row->expression, true, flags: JSON_THROW_ON_ERROR), $event) ? 'true' : 'false');
                (clone $query)->where('id', $row->id)->update(['state' => $state, 'decided_at' => now()]);
                $states[$row->decision_key] = $state;
                $this->timeline->record($workspace, $alert->id, 'policy.decision', details: ['key' => $row->decision_key, 'outcome' => $state]);
                foreach ((clone $query)->where('state', 'pending')->get() as $pending) {
                    if (self::guardState(json_decode($pending->guards, true, flags: JSON_THROW_ON_ERROR), $states) === 'cancelled') {
                        (clone $query)->where('id', $pending->id)->update(['state' => 'cancelled', 'decided_at' => now()]);
                        $states[$pending->decision_key] = 'cancelled';
                    }
                }
                $deliveries = DB::table('deliveries')->where('workspace_id', $workspace)->where('alert_id', $alert->id)->where('state', 'blocked');
                foreach ((clone $deliveries)->get() as $delivery) {
                    $status = self::guardState(json_decode($delivery->guards, true, flags: JSON_THROW_ON_ERROR), $states);
                    if ($status !== 'pending') {
                        $next = $status === 'cancelled' || ($delivery->stop_on_ack && $alert->acknowledged_at) ? 'cancelled' : 'queued';
                        (clone $deliveries)->where('id', $delivery->id)->update(['state' => $next, 'updated_at' => now()]);
                    }
                }

                return 1;
            }, 3);
        }

        return $count;
    }

    private static function guardState(array $guards, array $states): string
    {
        $pending = false;
        foreach ($guards as $key => $expected) {
            $state = $states[$key] ?? 'pending';
            if ($state === 'pending') {
                $pending = true;
            } elseif ($state !== ($expected ? 'true' : 'false')) {
                return 'cancelled';
            }
        }

        return $pending ? 'pending' : 'ready';
    }
}
