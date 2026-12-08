<?php

namespace App\Modules\Contacts\Presentation;

use App\Modules\Contacts\Application\Directory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class DirectoryController
{
    public function __construct(private Directory $directory) {}

    public function index(Request $request, string $workspace): Response
    {
        $this->directory->authorize($request->user(), $workspace);
        $contacts = DB::table('contacts')->where('workspace_id', $workspace)->orderBy('name')->paginate(25, pageName: 'contacts')->withQueryString();
        $groups = DB::table('contact_groups')->where('workspace_id', $workspace)->orderBy('name')->paginate(25, pageName: 'groups')->withQueryString();
        $rotations = DB::table('on_call_rotations')->where('workspace_id', $workspace)->orderBy('name')->paginate(25, pageName: 'rotations')->withQueryString();
        $rotations->through(function ($row) use ($workspace) {
            $row->current_contact_id = Directory::contactAt($workspace, $row, now());
            $row->calendar = [];
            $at = now();
            $end = $at->copy()->addDays(7);
            $windows = DB::table('on_call_overrides')->where('workspace_id', $workspace)->where('rotation_id', $row->id)->where('starts_at', '<', $end)->where('ends_at', '>', $at)->orderBy('starts_at')->limit(101)->get();
            $contacts = json_decode($row->contact_ids, true, flags: JSON_THROW_ON_ERROR);
            // Bound the preview to 100 intervals, even for one-minute rotations.
            for ($i = 0; $i < 100 && $at->lt($end); $i++) {
                $override = $windows->first(fn ($w) => Carbon::parse($w->starts_at, 'UTC')->lte($at) && Carbon::parse($w->ends_at, 'UTC')->gt($at));
                $start = Carbon::parse($row->starts_at, 'UTC');
                $elapsed = $at->getTimestamp() - $start->getTimestamp();
                $next = $override ? Carbon::parse($override->ends_at, 'UTC') : ($elapsed < 0 ? $start : $start->copy()->addSeconds((intdiv($elapsed, $row->shift_seconds) + 1) * $row->shift_seconds));
                $upcoming = $windows->first(fn ($w) => Carbon::parse($w->starts_at, 'UTC')->gt($at))?->starts_at;
                if ($upcoming) {
                    $next = $next->min(Carbon::parse($upcoming, 'UTC'));
                }
                $next = $next->min($end);
                $row->calendar[] = ['starts_at' => $at->copy()->setTimezone($row->timezone)->toIso8601String(), 'ends_at' => $next->copy()->setTimezone($row->timezone)->toIso8601String(), 'contact_id' => $override?->contact_id ?? ($elapsed < 0 ? null : $contacts[intdiv($elapsed, $row->shift_seconds) % count($contacts)])];
                $at = $next;
            }
            $row->calendar_truncated = $at->lt($end) || $windows->count() === 101;

            return $row;
        });
        $overrides = DB::table('on_call_overrides')->where('workspace_id', $workspace)->orderByDesc('starts_at')->paginate(25, pageName: 'overrides')->withQueryString();
        $destinations = DB::table('destinations')->where('workspace_id', $workspace)->select('id', 'name', 'channel', 'enabled')->orderBy('name')->limit(100)->get();
        $choices = DB::table('contacts')->where('workspace_id', $workspace)->select('id', 'name')->orderBy('name')->limit(100)->get();

        return Inertia::render('Directory', compact('workspace', 'contacts', 'groups', 'rotations', 'overrides', 'destinations', 'choices'));
    }

    public function store(Request $request, string $workspace, string $kind): RedirectResponse
    {
        $this->directory->save($request->user(), $workspace, $kind, $request->only(['name', 'members', 'starts_at', 'shift_seconds', 'timezone', 'require_verified']));

        return redirect()->route('directory.index', $workspace);
    }

    public function update(Request $request, string $workspace, string $kind, string $id): RedirectResponse
    {
        $this->directory->save($request->user(), $workspace, $kind, $request->only(['name', 'members', 'starts_at', 'shift_seconds', 'timezone', 'require_verified']), $id);

        return redirect()->route('directory.index', $workspace);
    }

    public function override(Request $request, string $workspace, string $rotation): RedirectResponse
    {
        $this->directory->override($request->user(), $workspace, $rotation, $request->only(['contact_id', 'starts_at', 'ends_at']));

        return redirect()->route('directory.index', $workspace);
    }
}
