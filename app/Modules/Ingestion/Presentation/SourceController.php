<?php

namespace App\Modules\Ingestion\Presentation;

use App\Contracts\WorkspaceAuthorization;
use App\Modules\Identity\Domain\MembershipRole;
use App\Modules\Ingestion\Application\Sources;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

final class SourceController
{
    public function __construct(private WorkspaceAuthorization $access, private Sources $sources) {}

    public function index(Request $request, string $workspace): InertiaResponse
    {
        $role = $this->access->role($request->user(), $workspace);
        abort_unless($role, 403);
        $manage = in_array($role, [MembershipRole::Owner, MembershipRole::Admin], true);
        $operate = $manage || $role === MembershipRole::Operator;
        $sources = DB::table('sources as s')->leftJoin('source_adapter_bindings as b', function ($join): void {
            $join->on('b.workspace_id', '=', 's.workspace_id')->on('b.source_id', '=', 's.id');
        })->where('s.workspace_id', $workspace)->select('s.id', 's.name', 's.transport', 's.enabled', 'b.adapter_version_id')->orderBy('s.name')->orderBy('s.id')->paginate(25, pageName: 'sources');
        $events = DB::table('ingress_events')->where('workspace_id', $workspace)->select('id', 'source_id', 'external_event_id', 'state', 'received_at')->orderByDesc('received_at')->orderByDesc('id')->paginate(25, pageName: 'events');

        return Inertia::render('Sources', compact('workspace', 'manage', 'operate', 'sources', 'events'));
    }

    public function event(Request $request, string $workspace, string $event): InertiaResponse
    {
        abort_unless($this->access->role($request->user(), $workspace), 403);
        $receipt = DB::table('ingress_events')->where('workspace_id', $workspace)->where('id', $event)->select('id', 'source_id', 'external_event_id', 'state', 'adapter_revision', 'received_at', 'normalized_at', 'content_pruned_at')->first();
        abort_unless($receipt, 404);
        $evaluations = DB::table('rule_evaluations as e')->join('rules as r', function ($join): void {
            $join->on('r.workspace_id', '=', 'e.workspace_id')->on('r.id', '=', 'e.rule_id');
        })->where('e.workspace_id', $workspace)->where('e.event_id', $receipt->id)->select('r.name', 'e.rule_id', 'e.rule_version_id', 'e.outcome', 'e.created_at')->orderBy('e.rule_id')->paginate(25);

        return Inertia::render('EventDetail', compact('workspace', 'receipt', 'evaluations'));
    }

    public function store(Request $request, string $workspace): Response|RedirectResponse
    {
        $data = $request->validate(['name' => 'required|string|max:100', 'transport' => 'required|in:native,webhook,manual,email,telegram,bale,sms']);

        $source = $this->sources->create($request->user(), $workspace, $data['name'], $data['transport']);
        if ($source['transport'] === 'manual') {
            return redirect()->route('sources.index', $workspace);
        }

        return $this->secret($workspace, $source);
    }

    public function rotate(Request $request, string $workspace, string $source): Response
    {
        return $this->secret($workspace, $this->sources->rotate($request->user(), $workspace, $source));
    }

    public function toggle(Request $request, string $workspace, string $source): RedirectResponse
    {
        $this->sources->toggle($request->user(), $workspace, $source);

        return redirect()->route('sources.index', $workspace);
    }

    private function secret(string $workspace, array $source): Response
    {
        return response()->view('workspaces.source-token', compact('workspace', 'source'))->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
