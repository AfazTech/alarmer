<?php

use App\Models\User;
use App\Modules\Alerts\Application\ExpireAlerts;
use App\Modules\Delivery\Application\DeliveryRelay;
use App\Modules\Delivery\Application\DestinationProbes;
use App\Modules\Identity\Application\InitializeOwner;
use App\Modules\Ingestion\Application\OutboxRelay;
use App\Modules\Operations\Application\Health;
use App\Modules\Reporting\Application\ContentRetention;
use App\Modules\Reporting\Application\Retention;
use App\Modules\Reporting\Application\Rollups;
use App\Modules\Rules\Application\PolicyRelay;
use App\Modules\Scheduling\Application\ScheduleRelay;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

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

Artisan::command('alarmer:user:create', function (): int {
    if (! DB::table('installation_state')->where('id', 1)->whereNotNull('initialized_at')->exists()) {
        $this->error('Initialize the owner first.');

        return 1;
    }

    $data = ['name' => $this->ask('Name'), 'email' => strtolower((string) $this->ask('Email')), 'password' => $this->secret('Password (minimum 12 characters)')];
    if (! is_string($data['password']) || $data['password'] !== $this->secret('Confirm password')) {
        $this->error('Passwords do not match.');

        return 1;
    }
    validator($data, ['name' => 'required|string|max:100', 'email' => 'required|email|max:254|unique:users,email', 'password' => 'required|string|min:12|max:72'])->validate();
    if (strlen($data['password']) > 72) {
        $this->error('Password must not exceed 72 bytes.');

        return 1;
    }
    User::create($data);
    $this->info('User created. Assign workspace membership as owner.');

    return 0;
})->purpose('Provision an account from the trusted local console');

Schedule::command('horizon:snapshot')->everyFiveMinutes();

Artisan::command('alarmer:outbox:relay', function (): int {
    $this->info('Dispatched '.app(OutboxRelay::class)->run().' ingress jobs.');

    Health::record('ingress');

    return 0;
});
Schedule::command('alarmer:outbox:relay')->everyTenSeconds();

Artisan::command('alarmer:delivery:relay', function (): int {
    $this->info('Dispatched '.app(DeliveryRelay::class)->run().' delivery jobs.');

    Health::record('delivery');

    return 0;
});
Schedule::command('alarmer:delivery:relay')->everyTenSeconds();

Artisan::command('alarmer:schedules:relay', function (): int {
    $this->info('Emitted '.app(ScheduleRelay::class)->run().' scheduled events.');

    Health::record('schedules');

    return 0;
});
Schedule::command('alarmer:schedules:relay')->everyTenSeconds();

Schedule::call(function (): void {
    app(ExpireAlerts::class)->run();
    Health::record('expiry');
})->name('alarmer:expire-alerts')->everyTenSeconds();

Schedule::call(function (): void {
    app(PolicyRelay::class)->run();
    Health::record('policy');
})->name('alarmer:policy-relay')->everyTenSeconds();

Schedule::call(fn () => DB::table('used_action_links')->where('expires_at', '<', now())->delete())->name('alarmer:prune-action-links')->daily();

Schedule::call(function (): void {
    app(DestinationProbes::class)->relay();
    Health::record('probes');
})->name('alarmer:probe-relay')->everyTenSeconds();

Schedule::call(fn () => app(Retention::class)->run())->name('alarmer:raw-retention')->hourly()->withoutOverlapping();
Schedule::call(fn () => app(ContentRetention::class)->run())->name('alarmer:content-retention')->hourly()->withoutOverlapping();
Schedule::call(fn () => app(Rollups::class)->daily())->name('alarmer:report-rollups')->dailyAt('00:15')->timezone('UTC')->withoutOverlapping();

Artisan::command('alarmer:health', function (): int {
    $data = app(Health::class)->metrics();
    $this->line(json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

    return $data['healthy'] ? 0 : 1;
})->purpose('Local operator metrics and scheduler heartbeat status');
