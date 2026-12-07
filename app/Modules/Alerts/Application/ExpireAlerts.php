<?php

namespace App\Modules\Alerts\Application;

use App\Modules\Delivery\Application\DeliveryPlan;
use Illuminate\Support\Facades\DB;

final class ExpireAlerts
{
    public function __construct(private DeliveryPlan $delivery, private Timeline $timeline) {}

    public function run(): int
    {
        $rows = DB::table('alerts')->where('state', 'active')->where('expires_at', '<=', now())->orderBy('expires_at')->limit(100)->get(['workspace_id', 'id']);
        $count = 0;
        foreach ($rows as $item) {
            $count += DB::transaction(function () use ($item): int {
                DB::table('workspaces')->where('id', $item->workspace_id)->lockForUpdate()->first();

                return $this->expire($item->workspace_id, $item->id) ? 1 : 0;
            }, 3);
        }

        return $count;
    }

    // Caller holds the workspace lock.
    public function expire(string $workspace, string $alert): bool
    {
        $row = DB::table('alerts')->where('workspace_id', $workspace)->where('id', $alert)->where('state', 'active')->where('expires_at', '<=', now())->lockForUpdate()->first();
        if (! $row) {
            return false;
        }
        DB::table('alerts')->where('workspace_id', $workspace)->where('id', $alert)->update(['state' => 'expired', 'expired_at' => now()]);
        DB::table('alert_identities')->where('workspace_id', $workspace)->where('rule_id', $row->rule_id)->where('identity_key', $row->identity_key)->where('active_alert_id', $alert)->update(['active_alert_id' => null, 'watermark' => max($row->last_occurred_at, now()->utc()->format('Y-m-d\TH:i:s.u\Z'))]);
        $this->delivery->cancel($workspace, $alert);
        $this->timeline->record($workspace, $alert, 'expired');

        return true;
    }
}
