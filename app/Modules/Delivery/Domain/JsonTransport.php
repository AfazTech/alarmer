<?php

namespace App\Modules\Delivery\Domain;

interface JsonTransport
{
    public function post(string $url, array $body, string $deliveryId, bool $telegram = false): Outcome;
}
