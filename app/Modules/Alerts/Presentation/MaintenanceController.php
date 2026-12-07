<?php

namespace App\Modules\Alerts\Presentation;

use App\Contracts\WorkspaceAuthorization;
use App\Modules\Identity\Application\Audit;
use App\Modules\Identity\Domain\MembershipRole;
use App\Modules\Scheduling\Domain\ScheduleClock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

final class MaintenanceController
{
    public function __construct(private WorkspaceAuthorization $access, private Audit $audit) {}

    public function index(Request $request, string $workspace): Response
    {
        $role = $this->access->role($request->user(), $workspace);
        abort_unless($role, 403);
        $manage = in_array($role, [MembershipRole::Owner, MembershipRole::Admin], true);
        $windows = DB::table('maintenance_windows')->where('workspace_id', $workspace)->orderByDesc('starts_at')->orderByDesc('id')->paginate(25);

        return Inertia::render('Maintenance', compact('workspace', 'manage', 'windows'));
    }

    public function store(Request $request, string $workspace): RedirectResponse
    {
        abort_unless($this->access->allows($request->user(), $workspace, MembershipRole::Owner, MembershipRole::Admin), 403);
        $data = $request->validate(['name' => 'required|string|max:100', 'starts_at' => 'required|string|max:40', 'ends_at' => 'required|string|max:40']);
        $start = ScheduleClock::definition(['kind' => 'once', 'timezone' => 'UTC', 'once_at' => $data['starts_at']])['at'];
        $end = ScheduleClock::definition(['kind' => 'once', 'timezone' => 'UTC', 'once_at' => $data['ends_at']])['at'];
        abort_unless($end > $start && $end > ScheduleClock::utc(now()), 422, 'Invalid maintenance window.');
        DB::transaction(function () use ($request, $workspace, $data, $start, $end): void {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            abort_unless($this->access->allows($request->user(), $workspace, MembershipRole::Owner, MembershipRole::Admin), 403);
            $id = (string) Str::ulid();
            DB::table('maintenance_windows')->insert(['id' => $id, 'workspace_id' => $workspace, 'name' => $data['name'], 'starts_at' => $start, 'ends_at' => $end, 'created_at' => now(), 'updated_at' => now()]);
            $this->audit->record($workspace, $request->user()->id, 'maintenance.created', ['window_id' => $id]);
        }, 3);

        return redirect()->route('maintenance.index', $workspace);
    }

    public function toggle(Request $request, string $workspace, string $window): RedirectResponse
    {
        DB::transaction(function () use ($request, $workspace, $window): void {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            abort_unless($this->access->allows($request->user(), $workspace, MembershipRole::Owner, MembershipRole::Admin), 403);
            $row = DB::table('maintenance_windows')->where('workspace_id', $workspace)->where('id', $window)->first();
            abort_unless($row, 404);
            DB::table('maintenance_windows')->where('workspace_id', $workspace)->where('id', $row->id)->update(['enabled' => ! $row->enabled, 'updated_at' => now()]);
            DB::table('deliveries')->where('workspace_id', $workspace)->where('respect_silence', true)->whereIn('state', ['queued', 'retryable_failure'])->update(['lease_until' => null]);
            $this->audit->record($workspace, $request->user()->id, 'maintenance.toggled', ['window_id' => $row->id, 'enabled' => ! $row->enabled]);
        }, 3);

        return redirect()->route('maintenance.index', $workspace);
    }
}
