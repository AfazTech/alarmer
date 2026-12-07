<?php

namespace App\Modules\Rules;

use Illuminate\Support\ServiceProvider;

final class RulesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Infrastructure/Migrations');
    }
}
