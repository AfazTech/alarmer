<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Application\InitializeOwner;
use App\Modules\Identity\Infrastructure\Workspace;
use App\Modules\Ingestion\Application\OutboxRelay;
use App\Modules\Ingestion\Application\Sources;
use App\Modules\Ingestion\Infrastructure\NormalizeEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class IngestionTest extends TestCase
{
    use RefreshDatabase;

    private function setupSource(string $transport = 'native'): array
    {
        $owner = app(InitializeOwner::class)->execute('Owner', 'owner@example.invalid', 'test-password-123', 'Personal');
        $space = Workspace::firstOrFail();

        return [$owner, $space, app(Sources::class)->create($owner, $space->id, 'Test', $transport)];
    }

    private function event(): array
    {
        return ['schema_version' => '1.0', 'event_id' => 'evt-1', 'type' => 'network.bgp.down', 'title' => 'BGP down', 'status' => 'firing', 'occurred_at' => '2026-12-07T10:00:00Z', 'labels' => ['team' => 'network']];
    }

    public function test_durable_ingress_deduplication_and_replay(): void
    {
        [, $space, $source] = $this->setupSource();
        $url = '/api/v1/events/'.$source['id'];
        $this->postJson($url, $this->event())->assertUnauthorized();
        $this->withToken($source['token'])->postJson($url, $this->event())->assertAccepted()->assertJsonPath('data.duplicate', false);
        $this->assertDatabaseCount('ingress_events', 1);
        $this->assertDatabaseCount('outbox_messages', 1);
        $this->postJson($url, array_reverse($this->event(), true))->assertOk()->assertJsonPath('data.duplicate', true);
        $this->postJson($url, array_replace($this->event(), ['title' => 'Different']))->assertConflict();
        $this->assertDatabaseCount('ingress_events', 1);
        $message = DB::table('outbox_messages')->first();
        (new NormalizeEvent('wrong-workspace', $message->id))->handle();
        $this->assertDatabaseHas('ingress_events', ['state' => 'accepted']);
        $this->assertSame(1, app(OutboxRelay::class)->run());
        $this->assertDatabaseHas('ingress_events', ['workspace_id' => $space->id, 'state' => 'normalized']);
        $this->assertNotNull(DB::table('outbox_messages')->first()->completed_at);
        (new NormalizeEvent($space->id, $message->id))->handle();
        $this->assertSame(0, app(OutboxRelay::class)->run());
    }

    public function test_source_authentication_validation_and_rotation(): void
    {
        [$owner, $space, $source] = $this->setupSource('webhook');
        $url = '/api/v1/webhooks/'.$source['id'];
        $this->withToken($source['token'])->postJson('/api/v1/events/'.$source['id'], $this->event())->assertUnauthorized();
        $this->postJson($url, array_replace($this->event(), ['workspace_id' => 'forged']))->assertUnprocessable();
        $this->postJson($url, array_replace($this->event(), ['occurred_at' => '2026-02-31T12:00:00Z']))->assertUnprocessable();
        $this->postJson($url, array_replace($this->event(), ['labels' => ['invalid' => 1]]))->assertUnprocessable();
        $this->postJson($url, array_replace($this->event(), ['message' => str_repeat('x', 66000)]))->assertStatus(413);
        $this->assertDatabaseCount('ingress_events', 0);
        $new = app(Sources::class)->rotate($owner, $space->id, $source['id']);
        $this->postJson($url, $this->event())->assertUnauthorized();
        $this->withToken($new['token'])->postJson($url, $this->event())->assertAccepted();
        app(Sources::class)->toggle($owner, $space->id, $source['id']);
        $this->postJson($url, $this->event())->assertUnauthorized();
    }

    public function test_lost_queue_message_is_republished_after_lease(): void
    {
        if (getenv('ALARMER_INFRA_TEST') !== '1') {
            $this->markTestSkipped('Requires isolated Redis and MariaDB.');
        }
        [, $space, $source] = $this->setupSource();
        $this->withToken($source['token'])->postJson('/api/v1/events/'.$source['id'], $this->event())->assertAccepted();
        config(['queue.default' => 'redis']);
        $relay = app(OutboxRelay::class);
        $queue = Queue::connection('redis');
        $this->assertSame(1, $relay->run());
        $job = $queue->pop('ingestion');
        $this->assertNotNull($job);
        $job->delete();
        $this->assertSame(0, $relay->run());
        DB::table('outbox_messages')->where('workspace_id', $space->id)->update(['available_at' => now()->subSecond()]);
        $this->assertSame(1, $relay->run());
        $this->assertSame(0, Artisan::call('queue:work', ['connection' => 'redis', '--queue' => 'ingestion', '--once' => true, '--sleep' => 0]));
        $this->assertDatabaseHas('ingress_events', ['workspace_id' => $space->id, 'state' => 'normalized']);
        $this->assertDatabaseHas('outbox_messages', ['workspace_id' => $space->id, 'dispatch_count' => 2]);
        $this->assertNotNull(DB::table('outbox_messages')->first()->completed_at);
    }

    public function test_workspace_source_access(): void
    {
        [$owner, $space, $source] = $this->setupSource();
        $other = Workspace::create(['name' => 'Other']);
        $viewer = User::create(['name' => 'Viewer', 'email' => 'viewer@example.invalid', 'password' => 'test-password']);
        DB::table('memberships')->insert(['workspace_id' => $space->id, 'user_id' => $viewer->id, 'role' => 'viewer']);
        $this->actingAs($owner)->get('/workspaces/'.$other->id.'/sources')->assertForbidden();
        $this->post('/workspaces/'.$other->id.'/sources/'.$source['id'].'/rotate')->assertForbidden();
        $this->get('/workspaces/'.$space->id.'/sources')->assertOk()->assertDontSee(hash('sha256', $source['token']))->assertDontSee($source['token']);
        $this->actingAs($viewer)->get('/workspaces/'.$space->id.'/sources')->assertOk();
        $this->post('/workspaces/'.$space->id.'/sources', ['name' => 'Bad', 'transport' => 'native'])->assertForbidden();
    }
}
