<?php

namespace App\Modules\Alerts\Application;

use App\Contracts\WorkspaceAuthorization;
use App\Models\User;
use App\Modules\Identity\Application\Audit;
use App\Modules\Identity\Domain\MembershipRole;
use App\Modules\Scheduling\Domain\ScheduleClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Maintenance
{
    public function __construct(private WorkspaceAuthorization $access, private Audit $audit) {}

    public function create(User $actor, string $workspace, array $input): string
    {
        abort_unless($this->access->allows($actor, $workspace, MembershipRole::Owner, MembershipRole::Admin), 403);
        $data = validator($input, ['name' => 'required|string|max:100', 'starts_at' => 'required|string|max:40', 'ends_at' => 'required|string|max:40'])->validate();
        $start = ScheduleClock::definition(['kind' => 'once', 'timezone' => 'UTC', 'once_at' => $data['starts_at']])['at'];
        $end = ScheduleClock::definition(['kind' => 'once', 'timezone' => 'UTC', 'once_at' => $data['ends_at']])['at'];
        abort_unless($end > $start && $end > ScheduleClock::utc(now()), 422, 'Invalid maintenance window.');

        return DB::transaction(function () use ($actor, $workspace, $data, $start, $end): string {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            abort_unless($this->access->allows($actor, $workspace, MembershipRole::Owner, MembershipRole::Admin), 403);
            $id = (string) Str::ulid();
            DB::table('maintenance_windows')->insert(['id' => $id, 'workspace_id' => $workspace, 'name' => $data['name'], 'starts_at' => $start, 'ends_at' => $end, 'created_at' => now(), 'updated_at' => now()]);
            $this->audit->record($workspace, $actor->id, 'maintenance.created', ['window_id' => $id]);

            return $id;
        }, 3);
    }

    public function toggle(User $actor, string $workspace, string $window): void
    {
        DB::transaction(function () use ($actor, $workspace, $window): void {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            abort_unless($this->access->allows($actor, $workspace, MembershipRole::Owner, MembershipRole::Admin), 403);
            $row = DB::table('maintenance_windows')->where('workspace_id', $workspace)->where('id', $window)->first();
            abort_unless($row, 404);
            DB::table('maintenance_windows')->where('workspace_id', $workspace)->where('id', $row->id)->update(['enabled' => ! $row->enabled, 'updated_at' => now()]);
            DB::table('deliveries')->where('workspace_id', $workspace)->where('respect_silence', true)->whereIn('state', ['queued', 'retryable_failure'])->update(['lease_until' => null]);
            $this->audit->record($workspace, $actor->id, 'maintenance.toggled', ['window_id' => $row->id, 'enabled' => ! $row->enabled]);
        }, 3);
    }
}
