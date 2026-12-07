<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Delivery\Application\Destinations;
use App\Modules\Identity\Application\InitializeOwner;
use App\Modules\Identity\Infrastructure\Workspace;
use App\Modules\Ingestion\Application\OutboxRelay;
use App\Modules\Rules\Application\Rules;
use App\Modules\Scheduling\Application\ScheduleRelay;
use App\Modules\Scheduling\Application\Schedules;
use App\Modules\Scheduling\Domain\ScheduleClock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SchedulingTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $this->travelTo(now()->setDate(2026, 12, 7)->setTime(10, 0, 0));
        $owner = app(InitializeOwner::class)->execute('Owner', 'owner@example.invalid', 'test-password-123', 'Personal');

        return [$owner, Workspace::firstOrFail()];
    }

    private function data(array $overrides = []): array
    {
        return array_replace(['name' => 'Check BGP', 'kind' => 'interval', 'interval_seconds' => 60, 'timezone' => 'UTC', 'missed_policy' => 'catch_up', 'title' => 'Check BGP', 'severity' => 'warning'], $overrides);
    }

    public function test_interval_catch_up_and_idempotent_occurrences(): void
    {
        [$owner, $space] = $this->fixture();
        $id = app(Schedules::class)->create($owner, $space->id, $this->data());
        $relay = app(ScheduleRelay::class);
        $this->assertSame(0, $relay->run());
        $this->travel(3)->minutes();
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(1, $relay->run());
        }
        $this->assertSame(0, $relay->run());
        $this->assertDatabaseCount('schedule_occurrences', 3);
        $this->assertDatabaseCount('ingress_events', 3);
        $this->assertDatabaseCount('outbox_messages', 3);
        $this->assertDatabaseHas('schedules', ['id' => $id, 'next_at' => '2026-12-07 10:04:00']);
        $events = DB::table('ingress_events')->orderBy('external_event_id')->get();
        $this->assertSame('schedule:'.$id.':20261207T100100Z', $events[0]->external_event_id);
        $canonical = json_decode($events[0]->canonical, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('2026-12-07T10:01:00.000000Z', $canonical['occurred_at']);
        $this->assertSame($canonical['event_id'], $canonical['external_alert_id']);
        $this->assertSame('schedule:1.0', $events[0]->adapter_revision);
        $this->assertSame(3, app(OutboxRelay::class)->run());
        $this->assertSame(3, DB::table('ingress_events')->where('state', 'normalized')->count());
    }

    public function test_skip_preserves_interval_anchor_and_once_completes(): void
    {
        [$owner, $space] = $this->fixture();
        $id = app(Schedules::class)->create($owner, $space->id, $this->data(['missed_policy' => 'skip']));
        $once = app(Schedules::class)->create($owner, $space->id, $this->data(['kind' => 'once', 'once_at' => '2026-12-07T11:03:30+01:00']));
        $relay = app(ScheduleRelay::class);
        $this->travel(210)->seconds();
        $this->assertSame(1, $relay->run());
        $this->assertDatabaseHas('schedule_occurrences', ['schedule_id' => $id, 'state' => 'skipped', 'event_id' => null]);
        $this->assertDatabaseHas('schedules', ['id' => $id, 'next_at' => '2026-12-07 10:04:00']);
        $this->assertDatabaseHas('schedules', ['id' => $once, 'next_at' => null, 'enabled' => false]);
        $this->assertSame(0, $relay->run());
        $this->travel(30)->seconds();
        $this->assertSame(1, $relay->run());
        $this->assertDatabaseCount('ingress_events', 2);
    }

    public function test_cron_timezone_and_dst_gap_and_fold(): void
    {
        $definition = ['cron' => '30 2 * * *'];
        $this->assertSame('2026-03-30 00:30:00', ScheduleClock::next('cron', $definition, 'Europe/Berlin', ScheduleClock::date('2026-03-29 00:00:00')));
        $first = ScheduleClock::next('cron', $definition, 'Europe/Berlin', ScheduleClock::date('2026-10-25 00:00:00'));
        $this->assertSame('2026-10-25 00:30:00', $first);
        $this->assertSame('2026-10-26 01:30:00', ScheduleClock::next('cron', $definition, 'Europe/Berlin', ScheduleClock::date($first)));
        $this->assertSame('2026-10-26 01:30:00', ScheduleClock::next('cron', $definition, 'Europe/Berlin', ScheduleClock::date('2026-10-25 01:15:00')));
        $this->assertSame('2026-12-07 10:05:00', ScheduleClock::next('cron', ['cron' => '*/5 * * * *'], 'UTC', ScheduleClock::date('2026-12-07 10:00:00')));
        [$owner, $space] = $this->fixture();
        $id = app(Schedules::class)->create($owner, $space->id, $this->data(['kind' => 'cron', 'cron' => '5 11 * * *', 'timezone' => 'Europe/Berlin']));
        $this->assertDatabaseHas('schedules', ['id' => $id, 'next_at' => '2026-12-07 10:05:00']);
        $this->travel(5)->minutes();
        $this->assertSame(1, app(ScheduleRelay::class)->run());
        $this->assertDatabaseHas('schedules', ['id' => $id, 'next_at' => '2026-12-08 10:05:00']);
    }

    public function test_scheduled_source_routes_through_rules_and_is_workspace_scoped(): void
    {
        [$owner, $space] = $this->fixture();
        $path = '/workspaces/'.$space->id;
        $this->actingAs($owner)->post($path.'/schedules', $this->data())->assertRedirect();
        $schedule = DB::table('schedules')->first();
        $source = DB::table('sources')->first();
        $this->assertSame('schedule', $source->transport);
        $this->get($path.'/schedules')->assertOk()->assertSee($source->id);
        $this->postJson($path.'/sources/'.$source->id.'/rotate')->assertUnprocessable();
        $this->postJson('/api/v1/events/'.$source->id, [])->assertUnauthorized();
        $other = Workspace::create(['name' => 'Other']);
        $this->get('/workspaces/'.$other->id.'/schedules')->assertForbidden();
        $viewer = User::create(['name' => 'Viewer', 'email' => 'viewer@example.invalid', 'password' => 'test-password']);
        DB::table('memberships')->insert(['workspace_id' => $space->id, 'user_id' => $viewer->id, 'role' => 'viewer']);
        $this->actingAs($viewer)->get($path.'/schedules')->assertOk();
        $this->postJson($path.'/schedules', $this->data())->assertForbidden();
        $this->postJson($path.'/schedules/'.$schedule->id.'/toggle')->assertForbidden();
        $this->actingAs($owner)->post($path.'/schedules/'.$schedule->id.'/toggle')->assertRedirect();
        $this->travel(1)->minutes();
        $this->assertSame(0, app(ScheduleRelay::class)->run());
        $this->post($path.'/schedules/'.$schedule->id.'/toggle')->assertRedirect();
        $destination = app(Destinations::class)->create($owner, $space->id, ['name' => 'Test', 'channel' => 'email', 'target' => 'test@example.invalid', 'interval_seconds' => 1]);
        app(Rules::class)->publish($owner, $space->id, 'Reminder', json_encode([
            'schema_version' => '1.0', 'sources' => [$source->id], 'match' => ['op' => 'eq', 'path' => 'type', 'value' => 'schedule.reminder'],
            'identity' => ['external_alert_id'], 'entry' => 'notify', 'nodes' => [['id' => 'notify', 'kind' => 'notification', 'destinations' => [$destination], 'next' => 'end'], ['id' => 'end', 'kind' => 'finish']],
            'resolve' => ['automatic_recovery' => false, 'manual' => true], 'retry' => ['max_attempts' => 1, 'backoff_seconds' => 10],
        ], JSON_THROW_ON_ERROR));
        $this->assertSame(1, app(ScheduleRelay::class)->run());
        $this->assertSame(1, app(OutboxRelay::class)->run());
        $this->assertDatabaseHas('alerts', ['workspace_id' => $space->id, 'state' => 'active', 'title' => 'Check BGP']);
        $this->assertDatabaseHas('deliveries', ['workspace_id' => $space->id, 'destination_id' => $destination, 'state' => 'queued']);
        $this->assertDatabaseCount('schedule_occurrences', 1);
    }

    public function test_invalid_schedule_is_rejected_without_source(): void
    {
        [$owner, $space] = $this->fixture();
        $path = '/workspaces/'.$space->id.'/schedules';
        foreach ([
            ['timezone' => '+01:00'],
            ['interval_seconds' => 0],
            ['kind' => 'once', 'once_at' => '2026-02-31T12:00:00Z'],
            ['kind' => 'once', 'once_at' => '2026-12-07T09:00:00Z'],
            ['kind' => 'cron', 'cron' => 'invalid cron'],
        ] as $invalid) {
            $this->actingAs($owner)->postJson($path, $this->data($invalid))->assertUnprocessable();
        }
        $this->assertDatabaseCount('schedules', 0);
        $this->assertDatabaseCount('sources', 0);
    }
}
