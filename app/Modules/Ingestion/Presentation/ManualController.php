<?php

namespace App\Modules\Ingestion\Presentation;

use App\Modules\Ingestion\Application\ManualEvents;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

final class ManualController
{
    public function __construct(private ManualEvents $manual) {}

    public function create(Request $request, string $workspace, string $source): Response
    {
        $this->manual->authorize($request->user(), $workspace);
        $record = DB::table('sources')->where('workspace_id', $workspace)->where('id', $source)->where('transport', 'manual')->where('enabled', true)->first(['id', 'name']);
        abort_unless($record, 404);

        return Inertia::render('ManualEvent', ['workspace' => $workspace, 'source' => $record, 'eventId' => (string) Str::ulid(), 'occurredAt' => now()->utc()->format('Y-m-d\TH:i:s.u\Z')]);
    }

    public function store(Request $request, string $workspace, string $source): RedirectResponse
    {
        $result = $this->manual->submit($request->user(), $workspace, $source, $request->only(['event_id', 'external_alert_id', 'type', 'title', 'message', 'severity', 'status', 'occurred_at', 'resource']));

        return redirect()->route('events.show', [$workspace, $result['id']]);
    }
}
