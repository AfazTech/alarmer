<?php

namespace App\Modules\Delivery\Infrastructure;

final class BaleDriver extends TelegramDriver
{
    public function channel(): string
    {
        return 'bale';
    }

    public function capabilities(): array
    {
        return array_replace(parent::capabilities(), ['provider' => 'bale_bot']);
    }

    protected function baseUrl(): string
    {
        return 'https://tapi.bale.ai/bot';
    }
}
