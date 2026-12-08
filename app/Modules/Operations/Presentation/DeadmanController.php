<?php

namespace App\Modules\Operations\Presentation;

use App\Modules\Operations\Application\Health;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DeadmanController
{
    public function __invoke(Request $request, Health $health): JsonResponse
    {
        $secret = config('alarmer.deadman_token');
        $token = $request->bearerToken();
        abort_unless(is_string($secret) && strlen($secret) >= 32 && is_string($token) && hash_equals($secret, $token), 404);
        $status = $health->status();

        return response()->json(['status' => $status['healthy'] ? 'healthy' : 'stale'])->header('Cache-Control', 'no-store')->setStatusCode($status['healthy'] ? 200 : 503);
    }
}
