<?php

namespace App\Modules\Delivery\Presentation;

use App\Modules\Delivery\Application\Receipts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class ReceiptController
{
    public function __construct(private Receipts $receipts) {}

    public function rotate(Request $request, string $workspace, string $provider): Response
    {
        $token = $this->receipts->rotate($request->user(), $workspace, $provider);

        return response()->view('workspaces.receipt-token', compact('workspace', 'provider', 'token'))->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function receive(Request $request, string $provider): JsonResponse
    {
        abort_unless($request->isJson(), 415);
        abort_if(strlen($request->getContent()) > 8192, 413);
        $result = $this->receipts->accept($provider, $request->bearerToken(), $request->only(['event_id', 'delivery_id', 'provider_id', 'state']));

        return response()->json(['data' => $result], $result['duplicate'] ? 200 : 202)->header('Cache-Control', 'no-store');
    }
}
