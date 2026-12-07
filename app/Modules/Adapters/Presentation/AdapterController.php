<?php

namespace App\Modules\Adapters\Presentation;

use App\Modules\Adapters\Application\Adapters;
use App\Modules\Adapters\Domain\Mapping;
use App\Modules\Adapters\Domain\Presets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

final class AdapterController
{
    public function __construct(private Adapters $adapters) {}

    public function index(Request $request, string $workspace): InertiaResponse
    {
        $this->adapters->authorize($request->user(), $workspace);
        $versions = DB::table('adapter_versions as v')->join('adapters as a', function ($join): void {
            $join->on('a.workspace_id', '=', 'v.workspace_id')->on('a.id', '=', 'v.adapter_id');
        })->where('v.workspace_id', $workspace)->select('v.id', 'v.adapter_id', 'v.revision', 'v.created_at', 'a.name')->orderByDesc('v.id')->paginate(25);

        return Inertia::render('Adapters', ['workspace' => $workspace, 'versions' => $versions, 'preset' => Presets::zabbix(), 'sample' => Presets::sample()]);
    }

    public function publish(Request $request, string $workspace): RedirectResponse
    {
        $this->adapters->authorize($request->user(), $workspace);
        $data = $request->validate(['name' => 'required|string|max:100', 'definition' => 'required|string|max:65536', 'adapter_id' => 'nullable|string|size:26']);
        $this->adapters->publish($request->user(), $workspace, $data['name'], $data['definition'], $data['adapter_id'] ?? null);

        return redirect()->route('adapters.index', $workspace);
    }

    public function preview(Request $request, string $workspace): JsonResponse
    {
        $this->adapters->authorize($request->user(), $workspace);
        $data = $request->validate(['definition' => 'required|string|max:65536', 'payload' => 'required|string|max:65536']);

        return response()->json(['data' => Mapping::apply($data['definition'], $data['payload'])])->header('Cache-Control', 'no-store');
    }

    public function export(Request $request, string $workspace, string $version): Response
    {
        $this->adapters->authorize($request->user(), $workspace);
        $record = DB::table('adapter_versions')->where('workspace_id', $workspace)->where('id', $version)->first();
        abort_unless($record, 404);

        return response($record->definition)->header('Content-Type', 'application/json')->header('Content-Disposition', 'attachment; filename="adapter-'.$record->id.'.json"')->header('Cache-Control', 'no-store');
    }

    public function bind(Request $request, string $workspace, string $source): RedirectResponse
    {
        $this->adapters->authorize($request->user(), $workspace);
        $data = $request->validate(['version' => 'nullable|string|size:26']);
        $this->adapters->bind($request->user(), $workspace, $source, $data['version'] ?? null);

        return redirect()->route('sources.index', $workspace);
    }
}
