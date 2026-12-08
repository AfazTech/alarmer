<?php

namespace App\Modules\Simulator\Presentation;

use App\Modules\Identity\Application\ApiKeys;
use App\Modules\Simulator\Application\LiveTest;
use App\Modules\Simulator\Application\Preview;
use App\Modules\Simulator\Application\Replay;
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

    public function replay(Request $request, string $workspace, Replay $replay): JsonResponse
    {
        return response()->json(['data' => $replay->run($request->user(), $workspace, $request->all())])->header('Cache-Control', 'no-store');
    }

    public function apiReplay(Request $request, string $workspace, Replay $replay): JsonResponse
    {
        $actor = $this->keys->authorize($request->bearerToken(), $workspace, 'simulator:run');

        return response()->json(['data' => $replay->run($actor, $workspace, $request->all())])->header('Cache-Control', 'no-store');
    }

    public function live(Request $request, string $workspace, LiveTest $test): JsonResponse
    {
        return response()->json(['data' => $test->request($request->user(), $workspace, $request->all())], 202)->header('Cache-Control', 'no-store');
    }

    public function liveStatus(Request $request, string $workspace, string $id, LiveTest $test): JsonResponse
    {
        return response()->json(['data' => $test->status($request->user(), $workspace, $id)])->header('Cache-Control', 'no-store');
    }

    public function apiLive(Request $request, string $workspace, LiveTest $test): JsonResponse
    {
        // Recheck the live-send key after obtaining the workspace lock.
        $this->keys->authorize($request->bearerToken(), $workspace, 'simulator:live');

        return DB::transaction(function () use ($request, $workspace, $test): JsonResponse {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $actor = $this->keys->authorize($request->bearerToken(), $workspace, 'simulator:live');

            return response()->json(['data' => $test->request($actor, $workspace, $request->all())], 202)->header('Cache-Control', 'no-store');
        }, 3);
    }

    public function apiLiveStatus(Request $request, string $workspace, string $id, LiveTest $test): JsonResponse
    {
        $actor = $this->keys->authorize($request->bearerToken(), $workspace, 'simulator:live');

        return response()->json(['data' => $test->status($actor, $workspace, $id)])->header('Cache-Control', 'no-store');
    }

    public function api(Request $request, string $workspace): JsonResponse
    {
        $actor = $this->keys->authorize($request->bearerToken(), $workspace, 'simulator:run');

        return response()->json(['data' => $this->preview->run($actor, $workspace, $request->all())])->header('Cache-Control', 'no-store');
    }
}
