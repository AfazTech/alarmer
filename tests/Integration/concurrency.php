<?php

use App\Modules\Alerts\Application\ExpireAlerts;
use App\Modules\Delivery\Application\DeliveryRelay;
use App\Modules\Delivery\Application\Destinations;
use App\Modules\Delivery\Domain\Outcome;
use App\Modules\Delivery\Domain\Provider;
use App\Modules\Delivery\Infrastructure\SendDelivery;
use App\Modules\Identity\Application\InitializeOwner;
use App\Modules\Identity\Infrastructure\Workspace;
use App\Modules\Ingestion\Application\AcceptEvent;
use App\Modules\Ingestion\Application\OutboxRelay;
use App\Modules\Ingestion\Application\Sources;
use App\Modules\Ingestion\Infrastructure\NormalizeEvent;
use App\Modules\Rules\Application\PolicyRelay;
use App\Modules\Rules\Application\Rules;
use App\Modules\Scheduling\Application\ScheduleRelay;
use App\Modules\Scheduling\Application\Schedules;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

// Opt-in, fresh disposable database and Redis only. No real provider is used.
if (getenv('ALARMER_CONCURRENCY_TEST') !== '1' || getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'alarmer_test' || getenv('DB_URL')) {
    fwrite(STDERR, "Refusing to run without explicit disposable test environment.\n");
    exit(2);
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('database.default') !== 'mysql' || config('database.connections.mysql.database') !== 'alarmer_test') {
    throw new RuntimeException('Unexpected test database configuration.');
}
config(['queue.default' => 'redis', 'mail.default' => 'log']);
$mode = $argv[1] ?? 'parent';
$app->instance(Provider::class, new class($mode) implements Provider
{
    public function __construct(private string $mode) {}

    public function send(string $channel, array $configuration, array $payload, string $deliveryId): Outcome
    {
        $path = getenv('ALARMER_CONCURRENCY_LOG');
        if (! $path) {
            throw new RuntimeException('Missing probe log.');
        }
        file_put_contents($path, json_encode(['id' => $deliveryId], JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);
        if ($this->mode === 'crash-worker') {
            posix_kill(getmypid(), SIGKILL);
        }
        usleep(100000);

        return new Outcome('accepted', providerId: 'concurrency-fake');
    }
});
if ($mode !== 'parent') {
    $result = match ($mode) {
        'schedule' => app(ScheduleRelay::class)->run(),
        'outbox' => app(OutboxRelay::class)->run(),
        'policy' => app(PolicyRelay::class)->run(),
        'delivery' => app(DeliveryRelay::class)->run(),
        'expire' => app(ExpireAlerts::class)->run(),
        'ingestion-worker' => Artisan::call('queue:work', ['connection' => 'redis', '--queue' => 'ingestion', '--once' => true, '--sleep' => 0]),
        'delivery-worker', 'crash-worker' => Artisan::call('queue:work', ['connection' => 'redis', '--queue' => 'delivery', '--once' => true, '--sleep' => 0]),
        default => throw new RuntimeException('Unsupported worker mode.'),
    };
    echo $result.PHP_EOL;
    exit(0);
}
function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}
function race(string $mode, int $count = 2, bool $crash = false): void
{
    $processes = [];
    for ($i = 0; $i < $count; $i++) {
        $pipes = [];
        $process = proc_open([PHP_BINARY, __FILE__, $mode], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        check(is_resource($process), 'Cannot launch independent worker.');
        fclose($pipes[0]);
        $processes[] = [$process, $pipes];
    }
    foreach ($processes as [$process, $pipes]) {
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        check($crash ? $code !== 0 : $code === 0, $mode.' worker unexpected exit: '.$code.' '.$out.' '.$err);
    }
}
check(Artisan::call('migrate', ['--force' => true]) === 0, 'Migration failed.');
check(DB::table('users')->count() === 0 && DB::table('workspaces')->count() === 0, 'Refusing a nonempty test installation.');
check(Queue::connection('redis')->size('ingestion') === 0 && Queue::connection('redis')->size('delivery') === 0, 'Refusing nonempty test queues.');
$log = tempnam(sys_get_temp_dir(), 'alarmer-concurrency-');
check($log !== false, 'Cannot create probe log.');
putenv('ALARMER_CONCURRENCY_LOG='.$log);
try {
    $actor = app(InitializeOwner::class)->execute('Concurrency', 'concurrency@example.invalid', 'test-password-123', 'Disposable');
    $workspace = Workspace::firstOrFail();
    $schedule = app(Schedules::class)->create($actor, $workspace->id, ['name' => 'Race', 'kind' => 'interval', 'interval_seconds' => 60, 'timezone' => 'UTC', 'missed_policy' => 'catch_up', 'title' => 'Race', 'severity' => 'critical']);
    $source = DB::table('schedules')->where('id', $schedule)->first()->source_id;
    $destination = app(Destinations::class)->create($actor, $workspace->id, ['name' => 'Fake', 'channel' => 'webhook', 'target' => 'https://example.invalid/race', 'interval_seconds' => 1]);
    $definition = [
        'schema_version' => '1.0', 'sources' => [$source], 'match' => ['op' => 'eq', 'path' => 'severity', 'value' => 'critical'], 'identity' => ['external_alert_id'],
        'entry' => 'check', 'nodes' => [['id' => 'check', 'kind' => 'condition', 'expression' => ['path' => 'alert.acknowledged', 'op' => 'eq', 'value' => false], 'true' => 'notify', 'false' => 'end'], ['id' => 'notify', 'kind' => 'notification', 'destinations' => [$destination], 'next' => 'end'], ['id' => 'end', 'kind' => 'finish']],
        'resolve' => ['automatic_recovery' => true, 'manual' => true], 'retry' => ['max_attempts' => 1, 'backoff_seconds' => 10],
    ];
    app(Rules::class)->publish($actor, $workspace->id, 'Race', json_encode($definition, JSON_THROW_ON_ERROR));
    DB::table('schedules')->where('id', $schedule)->update(['next_at' => now()->subSecond()]);
    race('schedule');
    check(DB::table('schedule_occurrences')->count() === 1 && DB::table('ingress_events')->count() === 1, 'Scheduler duplicated occurrence.');
    race('outbox');
    check(Queue::connection('redis')->size('ingestion') === 1, 'Outbox relay did not claim once.');
    $message = DB::table('outbox_messages')->first();
    Queue::connection('redis')->push(new NormalizeEvent($workspace->id, $message->id), '', 'ingestion');
    race('ingestion-worker');
    check(DB::table('alerts')->count() === 1 && DB::table('policy_decisions')->count() === 1 && DB::table('deliveries')->count() === 1, 'Duplicate ingress worker created multiple logical rows.');
    race('policy');
    check(DB::table('policy_decisions')->where('state', 'true')->count() === 1 && DB::table('deliveries')->where('state', 'queued')->count() === 1, 'Policy relay duplicated step.');
    race('delivery');
    check(Queue::connection('redis')->size('delivery') === 1, 'Delivery relay duplicated queue claim.');
    $delivery = DB::table('deliveries')->first();
    Queue::connection('redis')->push(new SendDelivery($workspace->id, $delivery->id), '', 'delivery');
    race('delivery-worker');
    check(DB::table('delivery_attempts')->count() === 1 && DB::table('deliveries')->where('state', 'accepted')->count() === 1, 'Duplicate delivery worker performed multiple attempts.');
    check(count(file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) === 1, 'Expected one fake provider call.');
    DB::table('alerts')->update(['expires_at' => now()->subSecond()]);
    race('expire');
    check(DB::table('alerts')->where('state', 'expired')->count() === 1 && DB::table('alert_timeline')->where('action', 'expired')->count() === 1, 'Concurrent expiry duplicated transition.');
    echo "CONCURRENCY_OK: two independent processes per stage; one occurrence/event/decision/delivery/provider call/expiry.\n";

    // Fresh native rule: deliberately kill a worker after fake provider I/O.
    $native = app(Sources::class)->create($actor, $workspace->id, 'Native', 'native');
    $definition['sources'] = [$native['id']];
    $definition['entry'] = 'notify';
    $definition['nodes'] = array_slice($definition['nodes'], 1);
    app(Rules::class)->publish($actor, $workspace->id, 'Crash', json_encode($definition, JSON_THROW_ON_ERROR));
    $make = fn ($id) => json_encode(['schema_version' => '1.0', 'event_id' => $id, 'external_alert_id' => $id, 'type' => 'load.fixture', 'title' => 'Test', 'status' => 'firing', 'severity' => 'critical', 'occurred_at' => now()->utc()->format('Y-m-d\TH:i:s.u\Z')], JSON_THROW_ON_ERROR);
    app(AcceptEvent::class)->execute($native['id'], 'native', $native['token'], $make('crash'));
    app(OutboxRelay::class)->run();
    race('ingestion-worker', 1);
    DB::table('destinations')->where('id', $destination)->update(['next_send_at' => null]);
    app(DeliveryRelay::class)->run();
    race('crash-worker', 1, true);
    $crashed = DB::table('deliveries')->where('state', 'sending')->first();
    check($crashed && count(file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) === 2, 'Crash did not occur after provider call.');
    DB::table('deliveries')->where('id', $crashed->id)->update(['lease_until' => now()->subSecond()]);
    Queue::connection('redis')->push(new SendDelivery($workspace->id, $crashed->id), '', 'delivery');
    race('delivery-worker', 1);
    check(DB::table('deliveries')->where('id', $crashed->id)->value('state') === 'unknown', 'Expired sending lease not classified unknown.');
    check(count(file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) === 2, 'Ambiguous send repeated.');
    echo "CRASH_OK: actual worker killed after fake provider call; expired lease classified unknown without resend.\n";

    // Bounded local benchmark, not external provider throughput.
    $start = hrtime(true);
    for ($i = 0; $i < 100; $i++) {
        app(AcceptEvent::class)->execute($native['id'], 'native', $native['token'], $make('load-'.$i));
    }
    $accepted = (hrtime(true) - $start) / 1e9;
    $start = hrtime(true);
    config(['queue.default' => 'sync']);
    check(app(OutboxRelay::class)->run() === 100, 'Expected 100 outbox rows.');
    $evaluated = (hrtime(true) - $start) / 1e9;
    check(DB::table('ingress_events')->count() === 102 && DB::table('alerts')->count() === 102 && DB::table('deliveries')->count() === 102, 'Load fixture counts mismatch.');
    echo json_encode(['benchmark_events' => 100, 'accept_seconds' => round($accepted, 3), 'evaluate_seconds' => round($evaluated, 3), 'accept_events_per_second' => round(100 / $accepted, 1), 'evaluate_events_per_second' => round(100 / $evaluated, 1)], JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    unlink($log);
}
