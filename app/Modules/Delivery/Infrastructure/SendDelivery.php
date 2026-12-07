<?php

namespace App\Modules\Delivery\Infrastructure;

use App\Modules\Delivery\Application\DispatchDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;

final class SendDelivery implements ShouldQueue
{
    public function __construct(public string $workspace, public string $deliveryId) {}

    public function handle(DispatchDelivery $dispatch): void
    {
        $dispatch->run($this->workspace, $this->deliveryId);
    }
}
