<?php

namespace App\Modules\Delivery\Infrastructure;

final class SmsDriver extends AbstractGatewayDriver
{
    public function channel(): string
    {
        return 'sms';
    }

    protected function targetPattern(): string
    {
        return '/^\+[1-9][0-9]{6,14}$/D';
    }

    protected function bodyLimit(): int
    {
        return 1600;
    }
}
