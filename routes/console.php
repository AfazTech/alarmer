<?php

use App\Modules\Identity\Application\InitializeOwner;
use Illuminate\Support\Facades\Artisan;

Artisan::command('alarmer:install', function (): int {
    $name = $this->ask('Owner name');
    $email = $this->ask('Owner email');
    $workspace = $this->ask('Workspace name', 'Personal');
    $password = $this->secret('Password (minimum 12 characters)');
    if (! is_string($password) || $password !== $this->secret('Confirm password')) {
        $this->error('Passwords do not match.');

        return 1;
    }
    app(InitializeOwner::class)->execute((string) $name, (string) $email, $password, (string) $workspace);
    $this->info('Owner and workspace created.');

    return 0;
})->purpose('Initialize the first owner via a trusted local console');
