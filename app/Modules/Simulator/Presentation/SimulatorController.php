<?php

namespace App\Modules\Simulator\Presentation;

use App\Modules\Identity\Application\ApiKeys;
use App\Modules\Simulator\Application\Preview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class SimulatorController
{
    public function __construct(private Preview $preview, private ApiKeys $keys) {}

    public function index(Request $request, string $workspace): Response
    {
        $this->preview->authorize($request->user(), $workspace);
        $rules = DB::table('rules')->where('workspace_id', $workspace)->select('id', 'name', 'active_revision')->orderBy('name')->orderBy('id')->paginate(50);

        return Inertia::render('Simulator', compact('workspace', 'rules'));
    }

    public function run(Request $request, string $workspace): JsonResponse
    {
        return response()->json(['data' => $this->preview->run($request->user(), $workspace, $request->all())])->header('Cache-Control', 'no-store');
    }

    public function api(Request $request, string $workspace): JsonResponse
    {
        $actor = $this->keys->authorize($request->bearerToken(), $workspace, 'simulator:run');

        return response()->json(['data' => $this->preview->run($actor, $workspace, $request->all())])->header('Cache-Control', 'no-store');
    }
}
