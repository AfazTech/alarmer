<?php

namespace App\Modules\Delivery\Infrastructure;

use App\Modules\Delivery\Application\ChannelRegistry;
use App\Modules\Delivery\Domain\ChannelDriver;
use App\Modules\Delivery\Domain\GatewayTransport;
use App\Modules\Delivery\Domain\Outcome;
use Illuminate\Validation\ValidationException;

abstract class AbstractGatewayDriver implements ChannelDriver
{
    public function __construct(private GatewayTransport $transport) {}

    abstract protected function targetPattern(): string;

    abstract protected function bodyLimit(): int;

    public function capabilities(): array
    {
        return [
            'provider' => 'alarmer_https_gateway_v1',
            'target' => $this->channel() === 'push' ? 'device_reference' : 'e164_phone',
            'max_body' => $this->bodyLimit(), 'authentication' => 'bearer',
            'inbound' => false, 'interactive' => false, 'receipts' => true, 'test_mode' => 'verification_probe',
        ];
    }

    public function configuration(array $input): array
    {
        if (! is_string($input['endpoint'] ?? null) || strlen($input['endpoint']) > 2048 || HttpTransport::host($input['endpoint']) === null) {
            throw ValidationException::withMessages(['endpoint' => 'A public HTTPS gateway URL on port 443 is required.']);
        }
        if (! is_string($input['token'] ?? null) || ! preg_match('/^[A-Za-z0-9._~+\/=:-]{16,256}$/D', $input['token'])) {
            throw ValidationException::withMessages(['token' => 'Invalid bearer token.']);
        }
        if (! is_string($input['target'] ?? null) || ! preg_match($this->targetPattern(), $input['target'])) {
            throw ValidationException::withMessages(['target' => 'Invalid destination identifier.']);
        }

        return ['endpoint' => $input['endpoint'], 'token' => $input['token'], 'target' => $input['target']];
    }

    public function send(array $configuration, array $payload, string $deliveryId): Outcome
    {
        $message = ChannelRegistry::message($payload);
        if ($message === '' || mb_strlen($message) > $this->bodyLimit()) {
            return new Outcome('permanent_failure', 'channel_body_limit');
        }

        return $this->transport->postGateway($configuration['endpoint'], $configuration['token'], [
            'schema_version' => '1.0',
            'channel' => $this->channel(),
            'delivery_id' => $deliveryId,
            'target' => $configuration['target'],
            'message' => $message,
        ], $deliveryId);
    }
}
