<?php

namespace App\Modules\Alerts\Application;

use App\Contracts\WorkspaceAuthorization;
use App\Models\User;
use App\Modules\Delivery\Application\DeliveryPlan;
use App\Modules\Rules\Domain\LinearPolicy;
use Illuminate\Support\Facades\DB;

final class AlertActions
{
    public function __construct(private WorkspaceAuthorization $access, private Timeline $timeline, private DeliveryPlan $delivery) {}

    public function apply(User $actor, string $workspace, string $alert, string $action, ?int $minutes = null): void
    {
        DB::transaction(function () use ($actor, $workspace, $alert, $action, $minutes): void {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $role = $this->access->role($actor, $workspace);
            abort_unless($role, 403);
            $row = DB::table('alerts')->where('workspace_id', $workspace)->where('id', $alert)->lockForUpdate()->first();
            abort_unless($row, 404);
            $version = DB::table('rule_versions')->where('workspace_id', $workspace)->where('id', $row->rule_version_id)->first();
            $actions = LinearPolicy::actions(json_decode($version->definition, true, flags: JSON_THROW_ON_ERROR));
            $permission = $action === 'unsilence' ? 'silence' : $action;
            abort_unless(isset($actions[$permission]) && in_array($role->value, $actions[$permission], true), 403);
            abort_unless($row->state === 'active', 409, 'Alert is no longer active.');
            if ($action === 'acknowledge') {
                if ($row->acknowledged_at) {
                    return;
                }
                DB::table('alerts')->where('workspace_id', $workspace)->where('id', $alert)->update(['acknowledged_at' => now(), 'acknowledged_by' => $actor->id]);
                $cancelled = $this->delivery->stopAcknowledged($workspace, $alert);
                $this->timeline->record($workspace, $alert, 'acknowledged', details: ['actor_id' => $actor->id, 'cancelled_steps' => $cancelled]);

                return;
            }
            abort_unless(in_array($action, ['silence', 'unsilence'], true), 422);
            abort_if($action === 'silence' && ($minutes === null || $minutes < 1 || $minutes > 10080), 422);
            $until = $action === 'silence' ? now()->addMinutes($minutes) : null;
            DB::table('alerts')->where('workspace_id', $workspace)->where('id', $alert)->update(['silenced_until' => $until]);
            // Reclaim pending queue leases; already-claimed sends cannot be unsent.
            DB::table('deliveries')->where('workspace_id', $workspace)->where('alert_id', $alert)->where('respect_silence', true)->whereIn('state', ['queued', 'retryable_failure'])->update(['lease_until' => null]);
            $this->timeline->record($workspace, $alert, $action === 'silence' ? 'silenced' : 'unsilenced', details: ['actor_id' => $actor->id, 'until' => $until?->toIso8601String()]);
        }, 3);
    }
}
