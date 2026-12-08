<?php

namespace App\Modules\Alerts\Application;

use App\Contracts\WorkspaceAuthorization;
use App\Models\User;
use App\Modules\Identity\Domain\MembershipRole;
use Illuminate\Support\Facades\DB;

final class ResolveAlert
{
    public function __construct(private WorkspaceAuthorization $access, private EvaluateEvent $engine) {}

    public function execute(User $actor, string $workspace, string $alert): void
    {
        DB::transaction(function () use ($actor, $workspace, $alert): void {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            abort_unless($this->access->allows($actor, $workspace, MembershipRole::Owner, MembershipRole::Admin, MembershipRole::Operator), 403);
            $row = DB::table('alerts')->where('workspace_id', $workspace)->where('id', $alert)->lockForUpdate()->first();
            abort_unless($row, 404);
            $version = DB::table('rule_versions')->where('workspace_id', $workspace)->where('id', $row->rule_version_id)->first();
            abort_unless(json_decode($version->definition, true, flags: JSON_THROW_ON_ERROR)['resolve']['manual'], 403);
            if ($row->state === 'active') {
                $this->engine->close($workspace, $row->id, null, $actor->id);
                DB::table('alert_identities')->where('workspace_id', $workspace)->where('rule_id', $row->rule_id)->where('identity_key', $row->identity_key)->where('active_alert_id', $row->id)->update(['active_alert_id' => null, 'watermark' => max($row->last_occurred_at, now()->utc()->format('Y-m-d\TH:i:s.u\Z'))]);
            }
        }, 3);
    }
}
