<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Laravel\Horizon\Horizon;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        // Queue operations are available via trusted CLI; the system-wide dashboard is disabled.
        Horizon::auth(fn () => false);
    }
}
