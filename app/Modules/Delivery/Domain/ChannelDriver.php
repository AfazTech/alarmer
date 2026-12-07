<?php

namespace App\Modules\Delivery\Domain;

interface ChannelDriver
{
    public function channel(): string;

    /** Public capability metadata only; never credentials or destinations. */
    public function capabilities(): array;

    /** Return a validated, storable configuration or throw a validation exception. */
    public function configuration(array $input): array;

    public function send(array $configuration, array $payload, string $deliveryId): Outcome;
}
