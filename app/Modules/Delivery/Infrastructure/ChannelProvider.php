<?php

namespace App\Modules\Delivery\Infrastructure;

use App\Modules\Delivery\Application\ChannelRegistry;
use App\Modules\Delivery\Domain\Outcome;
use App\Modules\Delivery\Domain\Provider;

final class ChannelProvider implements Provider
{
    public function __construct(private ChannelRegistry $registry) {}

    public function send(string $channel, array $configuration, array $payload, string $deliveryId): Outcome
    {
        return $this->registry->get($channel)?->send($configuration, $payload, $deliveryId) ?? new Outcome('permanent_failure', 'unsupported_channel');
    }
}
