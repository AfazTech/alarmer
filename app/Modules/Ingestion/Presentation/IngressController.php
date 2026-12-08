<?php

namespace App\Modules\Ingestion\Presentation;

use App\Modules\Ingestion\Application\AcceptEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class IngressController
{
    public function __construct(private AcceptEvent $accept) {}

    public function native(Request $request, string $source): JsonResponse
    {
        return $this->receive($request, $source, 'native');
    }

    public function webhook(Request $request, string $source): JsonResponse
    {
        return $this->receive($request, $source, 'webhook');
    }

    public function inbound(Request $request, string $channel, string $source): JsonResponse
    {
        return $this->receive($request, $source, $channel);
    }

    public function telegram(Request $request, string $source): JsonResponse
    {
        abort_unless($request->isJson(), 415);
        $result = $this->accept->acceptTelegram($source, $request->header('X-Telegram-Bot-Api-Secret-Token'), $request->getContent());

        return response()->json(['data' => $result], isset($result['ignored']) || $result['duplicate'] ? 200 : 202)->header('Cache-Control', 'no-store');
    }

    private function receive(Request $request, string $source, string $transport): JsonResponse
    {
        abort_unless($request->isJson(), 415);
        $result = $this->accept->execute($source, $transport, $request->bearerToken(), $request->getContent());

        return response()->json(['data' => $result], $result['duplicate'] ? 200 : 202)->header('Cache-Control', 'no-store');
    }
}
