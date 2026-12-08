<?php

namespace App\Modules\Delivery\Infrastructure;

use App\Modules\Delivery\Domain\ChannelDriver;
use App\Modules\Delivery\Domain\JsonTransport;
use App\Modules\Delivery\Domain\Outcome;
use Illuminate\Validation\ValidationException;

final class WebhookDriver implements ChannelDriver
{
    public function __construct(private JsonTransport $http) {}

    public function channel(): string
    {
        return 'webhook';
    }

    public function capabilities(): array
    {
        return ['provider' => 'https_webhook', 'target' => 'https_url', 'max_body' => 16384, 'authentication' => 'none', 'inbound' => false, 'interactive' => false, 'receipts' => false, 'test_mode' => 'verification_probe'];
    }

    public function configuration(array $input): array
    {
        if (HttpTransport::host($input['target']) === null) {
            throw ValidationException::withMessages(['target' => 'A public HTTPS hostname on port 443 is required.']);
        }

        return ['url' => $input['target']];
    }

    public function send(array $configuration, array $payload, string $deliveryId): Outcome
    {
        return $this->http->post($configuration['url'], $payload['rendered']['json'] ?? $payload, $deliveryId);
    }
}
