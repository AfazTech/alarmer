<?php

namespace App\Modules\Delivery\Infrastructure;

final class CallDriver extends AbstractGatewayDriver
{
    public function channel(): string
    {
        return 'call';
    }

    protected function targetPattern(): string
    {
        return '/^\+[1-9][0-9]{6,14}$/D';
    }

    protected function bodyLimit(): int
    {
        return 2000;
    }
}
