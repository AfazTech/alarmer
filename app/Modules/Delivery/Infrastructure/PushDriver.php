<?php

namespace App\Modules\Delivery\Infrastructure;

final class PushDriver extends AbstractGatewayDriver
{
    public function channel(): string
    {
        return 'push';
    }

    protected function targetPattern(): string
    {
        return '/^[A-Za-z0-9._:-]{1,256}$/D';
    }

    protected function bodyLimit(): int
    {
        return 2000;
    }
}
