<?php

namespace App\Modules\Alerts\Presentation;

use App\Contracts\WorkspaceAuthorization;
use App\Modules\Alerts\Application\Maintenance;
use App\Modules\Identity\Domain\MembershipRole;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class MaintenanceController
{
    public function __construct(private WorkspaceAuthorization $access) {}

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
        app(Maintenance::class)->create($request->user(), $workspace, $request->all());

        return redirect()->route('maintenance.index', $workspace);
    }

    public function toggle(Request $request, string $workspace, string $window): RedirectResponse
    {
        app(Maintenance::class)->toggle($request->user(), $workspace, $window);

        return redirect()->route('maintenance.index', $workspace);
    }
}
