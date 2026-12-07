<?php

namespace App\Modules\Templates;

use Illuminate\Support\ServiceProvider;

final class TemplatesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Infrastructure/Migrations');
    }
}
