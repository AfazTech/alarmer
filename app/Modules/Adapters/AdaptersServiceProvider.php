<?php

namespace App\Modules\Adapters;

use Illuminate\Support\ServiceProvider;

final class AdaptersServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Infrastructure/Migrations');
    }
}
