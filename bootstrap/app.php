<?php

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', api: __DIR__.'/../routes/api.php', commands: __DIR__.'/../routes/console.php', health: '/up')
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectUsersTo('/workspaces');
        $middleware->web(append: [HandleInertiaRequests::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['token', 'target', 'endpoint', 'definition', 'payload', 'context', 'message', 'title', 'resource', 'external_alert_id', 'verification_code']);
        $exceptions->respond(function (Response $response, Throwable $e, Request $request): Response {
            if (! $request->is('api/*') || $response->getStatusCode() < 400 || ! $response instanceof JsonResponse) {
                return $response;
            }
            $status = $response->getStatusCode();
            $code = match ($status) {
                400 => 'bad_request', 401 => 'unauthenticated', 403 => 'forbidden', 404 => 'not_found',
                405 => 'method_not_allowed', 409 => 'conflict', 410 => 'content_expired', 413 => 'payload_too_large', 415 => 'unsupported_media_type',
                422 => 'validation_failed', 429 => 'rate_limited', 503 => 'unavailable', default => $status >= 500 ? 'internal_error' : 'request_rejected',
            };
            $data = json_decode((string) $response->getContent(), true);
            $body = $status >= 500 ? ['message' => 'Service could not complete the request.'] : ['message' => is_string($data['message'] ?? null) && $data['message'] !== '' ? $data['message'] : str_replace('_', ' ', ucfirst($code))];
            if ($status === 422 && is_array($data['errors'] ?? null)) {
                $body['errors'] = $data['errors'];
            }
            $body['code'] = $code;
            $response->setData($body);
            $response->headers->set('Cache-Control', 'no-store');

            return $response;
        });
        $exceptions->shouldRenderJsonWhen(fn (Request $request, Throwable $e): bool => $request->is('api/*') || $request->expectsJson());
    })
    ->create();
