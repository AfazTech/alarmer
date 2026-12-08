<?php

namespace App\Modules\Delivery\Infrastructure;

use App\Modules\Delivery\Application\ChannelRegistry;
use App\Modules\Delivery\Domain\ChannelDriver;
use App\Modules\Delivery\Domain\JsonTransport;
use App\Modules\Delivery\Domain\Outcome;
use Illuminate\Validation\ValidationException;

class TelegramDriver implements ChannelDriver
{
    public function __construct(private JsonTransport $http) {}

    public function channel(): string
    {
        return 'telegram';
    }

    public function capabilities(): array
    {
        return ['provider' => 'telegram_bot', 'target' => 'chat_id', 'max_body' => 4000, 'authentication' => 'bot_token', 'inbound' => false, 'interactive' => true, 'receipts' => false, 'test_mode' => 'verification_probe'];
    }

    public function configuration(array $input): array
    {
        if (! preg_match('/^-?[0-9]{1,20}$/D', $input['target']) || ! preg_match('/^[0-9]{5,20}:[A-Za-z0-9_-]{20,100}$/D', $input['token'] ?? '')) {
            throw ValidationException::withMessages(['target' => 'Invalid Telegram chat ID or bot token.']);
        }

        return ['target' => $input['target'], 'token' => $input['token']];
    }

    protected function baseUrl(): string
    {
        return 'https://api.telegram.org/bot';
    }

    public function send(array $configuration, array $payload, string $deliveryId): Outcome
    {
        return $this->http->post($this->baseUrl().$configuration['token'].'/sendMessage', ['chat_id' => $configuration['target'], 'text' => mb_substr(ChannelRegistry::message($payload), 0, 4000)], $deliveryId, true);
    }
}
