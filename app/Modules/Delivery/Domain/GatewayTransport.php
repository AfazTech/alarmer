<?php

namespace App\Modules\Delivery\Domain;

interface GatewayTransport
{
    public function postGateway(string $url, string $token, array $body, string $deliveryId): Outcome;
}
