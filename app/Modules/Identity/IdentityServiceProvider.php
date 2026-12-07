<?php

namespace App\Modules\Identity;

use App\Contracts\WorkspaceAuthorization;
use App\Modules\Identity\Application\WorkspaceAccess;
use Illuminate\Support\ServiceProvider;

class IdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(WorkspaceAuthorization::class, WorkspaceAccess::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Infrastructure/Migrations');
    }
}
