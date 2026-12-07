<?php

namespace App\Modules\Scheduling\Presentation;

use App\Contracts\WorkspaceAuthorization;
use App\Modules\Identity\Domain\MembershipRole;
use App\Modules\Scheduling\Application\Schedules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class ScheduleController
{
    public function __construct(private WorkspaceAuthorization $access, private Schedules $schedules) {}

    public function index(Request $request, string $workspace): Response
    {
        $role = $this->access->role($request->user(), $workspace);
        abort_unless($role, 403);
        $manage = in_array($role, [MembershipRole::Owner, MembershipRole::Admin], true);
        $schedules = DB::table('schedules')->where('workspace_id', $workspace)->select('id', 'source_id', 'name', 'kind', 'timezone', 'definition', 'missed_policy', 'enabled', 'next_at')->orderBy('name')->orderBy('id')->paginate(25, pageName: 'schedules')->withQueryString();
        $occurrences = DB::table('schedule_occurrences as o')->join('schedules as s', function ($join): void {
            $join->on('s.workspace_id', '=', 'o.workspace_id')->on('s.id', '=', 'o.schedule_id');
        })->where('o.workspace_id', $workspace)->select('o.id', 's.name', 'o.scheduled_at', 'o.state', 'o.event_id')->orderByDesc('o.scheduled_at')->orderByDesc('o.id')->paginate(25, pageName: 'occurrences')->withQueryString();

        return Inertia::render('Schedules', compact('workspace', 'manage', 'schedules', 'occurrences'));
    }

    public function store(Request $request, string $workspace): RedirectResponse
    {
        $this->schedules->create($request->user(), $workspace, $request->only(['name', 'kind', 'timezone', 'missed_policy', 'title', 'message', 'severity', 'cron', 'interval_seconds', 'once_at']));

        return redirect()->route('schedules.index', $workspace);
    }

    public function toggle(Request $request, string $workspace, string $schedule): RedirectResponse
    {
        $this->schedules->toggle($request->user(), $workspace, $schedule);

        return redirect()->route('schedules.index', $workspace);
    }
}
