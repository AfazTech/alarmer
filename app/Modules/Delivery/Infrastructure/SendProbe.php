<?php

namespace App\Modules\Delivery\Infrastructure;

use App\Modules\Delivery\Application\DestinationProbes;
use Illuminate\Contracts\Queue\ShouldQueue;

final class SendProbe implements ShouldQueue
{
    public function __construct(public string $workspace, public string $probeId) {}

    public function handle(DestinationProbes $probes): void
    {
        $probes->send($this->workspace, $this->probeId);
    }
}
