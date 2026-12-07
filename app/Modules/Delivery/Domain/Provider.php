<?php

namespace App\Modules\Delivery\Domain;

interface Provider
{
    /** Return a classified result; ambiguous network outcomes must not be retried automatically. */
    public function send(string $channel, array $configuration, array $payload, string $deliveryId): Outcome;
}
