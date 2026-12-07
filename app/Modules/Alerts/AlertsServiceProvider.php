<?php

namespace App\Modules\Alerts;

use Illuminate\Support\ServiceProvider;

final class AlertsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Infrastructure/Migrations');
    }
}
