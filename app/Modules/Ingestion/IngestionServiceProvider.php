<?php

namespace App\Modules\Ingestion;

use Illuminate\Support\ServiceProvider;

final class IngestionServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Infrastructure/Migrations');
    }
}
