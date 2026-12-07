<?php

namespace App\Modules\Delivery;

use App\Modules\Delivery\Application\ChannelRegistry;
use App\Modules\Delivery\Domain\GatewayTransport;
use App\Modules\Delivery\Domain\JsonTransport;
use App\Modules\Delivery\Domain\Provider;
use App\Modules\Delivery\Infrastructure\BaleDriver;
use App\Modules\Delivery\Infrastructure\CallDriver;
use App\Modules\Delivery\Infrastructure\ChannelProvider;
use App\Modules\Delivery\Infrastructure\EmailDriver;
use App\Modules\Delivery\Infrastructure\HttpTransport;
use App\Modules\Delivery\Infrastructure\PushDriver;
use App\Modules\Delivery\Infrastructure\SmsDriver;
use App\Modules\Delivery\Infrastructure\TelegramDriver;
use App\Modules\Delivery\Infrastructure\WebhookDriver;
use Illuminate\Support\ServiceProvider;

final class DeliveryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(JsonTransport::class, HttpTransport::class);
        $this->app->bind(GatewayTransport::class, HttpTransport::class);
        $this->app->tag([TelegramDriver::class, EmailDriver::class, WebhookDriver::class, BaleDriver::class, SmsDriver::class, CallDriver::class, PushDriver::class], 'alarmer.channel');
        $this->app->bind(ChannelRegistry::class, fn ($app) => new ChannelRegistry($app->tagged('alarmer.channel')));
        $this->app->bind(Provider::class, ChannelProvider::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Infrastructure/Migrations');
    }
}
