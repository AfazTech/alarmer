<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Adapters\Domain\Presets;
use App\Modules\Alerts\Application\ExpireAlerts;
use App\Modules\Contacts\Application\Directory;
use App\Modules\Delivery\Application\ChannelRegistry;
use App\Modules\Delivery\Application\DeliveryRelay;
use App\Modules\Delivery\Application\DestinationProbes;
use App\Modules\Delivery\Application\Destinations;
use App\Modules\Delivery\Application\DispatchDelivery;
use App\Modules\Delivery\Application\ManagedProfiles;
use App\Modules\Delivery\Application\ProviderInstances;
use App\Modules\Delivery\Application\Receipts;
use App\Modules\Delivery\Domain\Outcome;
use App\Modules\Delivery\Domain\Provider;
use App\Modules\Delivery\Infrastructure\ChannelProvider;
use App\Modules\Delivery\Infrastructure\HttpTransport;
use App\Modules\Delivery\Infrastructure\SendDelivery;
use App\Modules\Identity\Application\ApiKeys;
use App\Modules\Identity\Application\InitializeOwner;
use App\Modules\Identity\Infrastructure\Workspace;
use App\Modules\Ingestion\Application\OutboxRelay;
use App\Modules\Ingestion\Application\Sources;
use App\Modules\Operations\Application\Health;
use App\Modules\Reporting\Application\ContentRetention;
use App\Modules\Reporting\Application\Retention;
use App\Modules\Reporting\Application\Rollups;
use App\Modules\Rules\Application\PolicyRelay;
use App\Modules\Rules\Application\Rules;
use App\Modules\Templates\Application\Templates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

class PipelineTest extends TestCase
{
    use RefreshDatabase;

    private function setupPipeline(): array
    {
        $owner = app(InitializeOwner::class)->execute('Owner', 'owner@example.invalid', 'test-password-123', 'Personal');
        $workspace = Workspace::firstOrFail();
        $source = app(Sources::class)->create($owner, $workspace->id, 'Network', 'native');
        $destination = app(Destinations::class)->create($owner, $workspace->id, ['name' => 'Webhook', 'channel' => 'webhook', 'target' => 'https://example.invalid/alerts', 'interval_seconds' => 1]);
        $definition = [
            'schema_version' => '1.0',
            'sources' => [$source['id']],
            'match' => ['op' => 'and', 'args' => [['op' => 'eq', 'path' => 'severity', 'value' => 'critical'], ['op' => 'gte', 'path' => 'metadata.peer_asn', 'value' => 65000]]],
            'identity' => ['external_alert_id'],
            'entry' => 'notify',
            'nodes' => [['id' => 'notify', 'kind' => 'notification', 'destinations' => [$destination], 'next' => 'end'], ['id' => 'end', 'kind' => 'finish']],
            'resolve' => ['automatic_recovery' => true, 'manual' => true],
            'retry' => ['max_attempts' => 3, 'backoff_seconds' => 10],
        ];
        $rule = app(Rules::class)->publish($owner, $workspace->id, 'BGP', json_encode($definition, JSON_THROW_ON_ERROR));

        return [$owner, $workspace, $source, $destination, $definition, $rule];
    }

    private function event(array $source, string $id, string $time, string $status = 'firing', array $overrides = []): void
    {
        $this->withToken($source['token'])->postJson('/api/v1/events/'.$source['id'], array_replace([
            'schema_version' => '1.0', 'event_id' => $id, 'external_alert_id' => 'bgp-edge-1', 'type' => 'network.bgp', 'title' => 'BGP down', 'status' => $status, 'occurred_at' => $time, 'severity' => 'critical', 'metadata' => ['peer_asn' => 65001],
        ], $overrides))->assertAccepted();
        $this->assertSame(1, app(OutboxRelay::class)->run());
    }

    private function fake(Outcome ...$results): Provider
    {
        $provider = new class($results) implements Provider
        {
            public array $calls = [];

            public function __construct(private array $results) {}

            public function send(string $channel, array $configuration, array $payload, string $deliveryId): Outcome
            {
                $this->calls[] = [$channel, $configuration, $payload, $deliveryId];

                return array_shift($this->results) ?? new Outcome('accepted');
            }
        };
        $this->app->instance(Provider::class, $provider);

        return $provider;
    }

    public function test_management_api_parity_scopes_and_machine_errors(): void
    {
        [$owner, $workspace, $source, $destination, $definition, $rule] = $this->setupPipeline();
        $base = '/api/v1/workspaces/'.$workspace->id;
        $keys = app(ApiKeys::class);
        $read = $keys->issue($owner, $workspace->id, 'Reader', 5, ['configuration:read']);
        $key = $keys->issue($owner, $workspace->id, 'Management', 5, ['configuration:read', 'configuration:write', 'sources:write', 'rules:write', 'keys:manage', 'members:manage', 'retention:write']);
        $this->getJson($base.'/providers')->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
        $this->withToken($read)->postJson($base.'/providers', [])->assertForbidden()->assertJsonPath('code', 'forbidden');
        $this->withToken($key)->postJson($base.'/providers', [])->assertUnprocessable()->assertJsonPath('code', 'validation_failed')->assertJsonStructure(['errors']);
        $provider = $this->postJson($base.'/providers', ['name' => 'SMS provider', 'channel' => 'sms', 'token' => str_repeat('secret', 8), 'endpoint' => 'https://gateway.example.invalid/send', 'interval_seconds' => 10])->assertCreated()->json('data.id');
        $target = $this->postJson($base.'/destinations', ['name' => 'SMS endpoint', 'channel' => 'sms', 'provider_instance_id' => $provider, 'target' => '+12025550123', 'interval_seconds' => 1])->assertCreated()->json('data.id');
        $this->getJson($base.'/providers/'.$provider)->assertOk()->assertJsonMissingPath('data.configuration')->assertDontSee('secret')->assertDontSee('gateway.example.invalid');
        $this->postJson($base.'/providers/'.$provider.'/configure', ['name' => 'Updated', 'interval_seconds' => 20])->assertOk();
        $this->postJson($base.'/providers/'.$provider.'/rotate', ['token' => str_repeat('updated', 5), 'endpoint' => 'https://gateway.example.invalid/send'])->assertOk();
        $this->postJson($base.'/providers/'.$provider.'/enabled', ['enabled' => false])->assertOk()->assertJsonPath('data.enabled', false);
        $this->postJson($base.'/providers/'.$provider.'/enabled', ['enabled' => false])->assertOk()->assertJsonPath('data.enabled', false);
        $this->assertDatabaseHas('provider_instances', ['id' => $provider, 'enabled' => false, 'revision' => 2]);
        $this->postJson($base.'/providers/'.$provider.'/enabled', ['enabled' => true])->assertOk();
        $this->postJson($base.'/providers/'.$provider.'/receipt-token')->assertOk()->assertJsonStructure(['data' => ['token']]);
        $this->getJson($base.'/provider-catalog')->assertOk();
        $this->postJson($base.'/destinations/'.$target.'/probe', ['confirm_send' => true])->assertForbidden();
        $this->postJson($base.'/destinations/'.$target.'/enabled', ['enabled' => false])->assertOk();
        $this->postJson($base.'/destinations/'.$target.'/enabled', ['enabled' => true])->assertOk();
        $adapter = $this->postJson($base.'/adapters', ['name' => 'Zabbix', 'definition' => json_decode(Presets::zabbix(), true, flags: JSON_THROW_ON_ERROR)])->assertCreated()->json('data.id');
        $family = DB::table('adapter_versions')->where('id', $adapter)->value('adapter_id');
        $this->getJson($base.'/adapters/'.$family.'/versions')->assertOk()->assertJsonPath('data.0.id', $adapter);
        $this->postJson($base.'/adapters/preview', ['definition' => json_decode(Presets::zabbix(), true, flags: JSON_THROW_ON_ERROR), 'payload' => Presets::sample()])->assertOk();
        $webhook = $this->postJson($base.'/sources', ['name' => 'Webhook', 'transport' => 'webhook'])->assertCreated()->json('data.id');
        $this->postJson($base.'/sources/'.$webhook.'/adapter', ['version' => $adapter])->assertOk();
        $this->assertDatabaseHas('source_adapter_bindings', ['source_id' => $webhook, 'adapter_version_id' => $adapter]);
        $this->postJson($base.'/sources/'.$webhook.'/rotate')->assertOk()->assertJsonStructure(['data' => ['token']]);
        $this->postJson($base.'/sources/'.$webhook.'/enabled', ['enabled' => false])->assertOk();
        $template = $this->postJson($base.'/templates', ['name' => 'Test', 'definition' => ['sms' => '{{ event.title }}']])->assertCreated()->json('data.id');
        $family = DB::table('template_versions')->where('id', $template)->value('template_id');
        $this->getJson($base.'/templates/'.$family.'/versions')->assertOk()->assertJsonPath('data.0.id', $template);
        $this->postJson($base.'/templates/preview', ['definition' => ['sms' => '{{ event.title }}'], 'channel' => 'sms', 'context' => ['event' => ['title' => 'Test']]])->assertOk()->assertJsonPath('data.body', 'Test');
        $schedule = $this->postJson($base.'/schedules', ['name' => 'Interval', 'kind' => 'interval', 'timezone' => 'UTC', 'missed_policy' => 'catch_up', 'title' => 'Test', 'severity' => 'info', 'interval_seconds' => 60])->assertCreated()->json('data.id');
        $this->postJson($base.'/schedules/'.$schedule.'/enabled', ['enabled' => false])->assertOk();
        $contact = $this->postJson($base.'/contacts', ['name' => 'On call', 'members' => [$target], 'require_verified' => false])->assertCreated()->json('data.id');
        $group = $this->postJson($base.'/groups', ['name' => 'NOC', 'members' => [$contact]])->assertCreated()->json('data.id');
        $this->postJson($base.'/groups/'.$group.'/update', ['name' => 'Network', 'members' => [$contact]])->assertOk();
        $rotation = $this->postJson($base.'/rotations', ['name' => 'Shift', 'members' => [$contact], 'starts_at' => now()->utc()->subHour()->format('Y-m-d\TH:i:s\Z'), 'shift_seconds' => 3600, 'timezone' => 'UTC'])->assertCreated()->json('data.id');
        $this->postJson($base.'/rotations/'.$rotation.'/overrides', ['contact_id' => $contact, 'starts_at' => now()->utc()->addHour()->format('Y-m-d\TH:i:s\Z'), 'ends_at' => now()->utc()->addHours(2)->format('Y-m-d\TH:i:s\Z')])->assertCreated();
        $window = $this->postJson($base.'/maintenance', ['name' => 'Window', 'starts_at' => now()->utc()->addHour()->format('Y-m-d\TH:i:s\Z'), 'ends_at' => now()->utc()->addHours(2)->format('Y-m-d\TH:i:s\Z')])->assertCreated()->json('data.id');
        $this->postJson($base.'/maintenance/'.$window.'/enabled', ['enabled' => false])->assertOk();
        $this->postJson($base.'/rules/'.$rule.'/rollback', ['revision' => 1])->assertOk()->assertJsonPath('data.active_revision', 2);
        $this->postJson($base.'/rules/'.$rule.'/enabled', ['enabled' => false])->assertOk();
        $this->postJson($base.'/retention', ['raw_days' => 30, 'confirm' => true])->assertOk();
        $this->postJson($base.'/api-keys', ['name' => 'Escalated', 'days' => 1, 'scopes' => ['alerts:write']])->assertForbidden();
        $this->postJson($base.'/api-keys', ['name' => 'Longer', 'days' => 10, 'scopes' => ['configuration:read']])->assertForbidden();
        $child = $this->postJson($base.'/api-keys', ['name' => 'Child', 'days' => 1, 'scopes' => ['configuration:read']])->assertCreated()->json('data');
        $this->getJson($base.'/api-keys')->assertOk()->assertJsonMissingPath('data.0.token_hash')->assertDontSee($child['token']);
        $this->withToken($child['token'])->getJson($base.'/contacts')->assertOk();
        $this->postJson($base.'/contacts', ['name' => 'No', 'members' => [$target]])->assertForbidden();
        $this->withToken($key)->postJson($base.'/api-keys/'.$child['id'].'/revoke')->assertOk();
        $this->withToken($child['token'])->getJson($base.'/contacts')->assertUnauthorized();
        $user = User::create(['name' => 'New viewer', 'email' => 'new@example.invalid', 'password' => 'test-password']);
        $this->withToken($key)->postJson($base.'/members', ['email' => $user->email, 'role' => 'viewer'])->assertOk();
        $this->getJson($base.'/members')->assertOk();
        $this->postJson($base.'/members/'.$user->id.'/remove')->assertOk();
        $this->assertDatabaseMissing('memberships', ['workspace_id' => $workspace->id, 'user_id' => $user->id]);
        $other = Workspace::create(['name' => 'Other']);
        $this->postJson('/api/v1/workspaces/'.$other->id.'/providers/'.$provider.'/enabled', ['enabled' => false])->assertForbidden();
        $this->postJson($base.'/providers/'.$provider.'/update', [])->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->assertDatabaseHas('retention_settings', ['workspace_id' => $workspace->id, 'raw_days' => 30]);
    }

    public function test_deadman_authentication_and_real_redis_heartbeats(): void
    {
        if (env('ALARMER_INFRA_TEST') !== '1' && env('ALARMER_INFRA_TEST') !== 1) {
            $this->markTestSkipped('Requires disposable MariaDB/Redis infrastructure.');
        }
        $token = str_repeat('d', 40);
        config(['alarmer.deadman_token' => $token]);
        $health = app(Health::class);
        $redis = Redis::connection();
        foreach ($health::TASKS as $task) {
            $redis->del('alarmer:heartbeat:'.$task);
        }
        try {
            $this->getJson('/deadman')->assertNotFound();
            $this->withToken($token)->getJson('/deadman')->assertStatus(503)->assertJsonPath('status', 'stale');
            foreach ($health::TASKS as $task) {
                $health::record($task);
            }
            $this->getJson('/deadman')->assertOk()->assertExactJson(['status' => 'healthy']);
            $this->assertTrue($health->metrics()['healthy']);
            $redis->setex('alarmer:heartbeat:policy', 600, (string) now()->subSeconds(91)->getTimestamp());
            $this->getJson('/deadman')->assertStatus(503);
            $this->assertFalse($health->metrics()['tasks']['policy']['healthy']);
            config(['alarmer.deadman_token' => null]);
            $this->getJson('/deadman')->assertNotFound();
        } finally {
            foreach ($health::TASKS as $task) {
                $redis->del('alarmer:heartbeat:'.$task);
            }
        }
    }

    public function test_reporting_cursor_metrics_csv_and_raw_retention(): void
    {
        [$owner, $workspace, $source, $destination, $definition, $rule] = $this->setupPipeline();
        $fake = $this->fake();
        $this->freezeSecond();
        $this->event($source, 'report-1', '2026-12-08T10:00:00Z', overrides: ['title' => '=dangerous formula', 'external_alert_id' => 'report-1']);
        $this->event($source, 'report-2', '2026-12-08T10:00:01Z', overrides: ['external_alert_id' => 'report-2']);
        $first = DB::table('alerts')->where('title', '=dangerous formula')->first();
        DB::table('alerts')->where('id', $first->id)->update(['acknowledged_at' => now()->addSeconds(30), 'resolved_at' => now()->addSeconds(90), 'state' => 'resolved']);
        $date = now()->utc()->toDateString();
        $base = '/workspaces/'.$workspace->id;
        $api = '/api/v1'.$base;
        $keys = app(ApiKeys::class);
        $key = $keys->issue($owner, $workspace->id, 'Report reader', 1, ['reports:read']);
        $read = $keys->issue($owner, $workspace->id, 'Other scope', 1, ['alerts:read']);
        $this->withToken($read)->getJson($api.'/reports')->assertForbidden();
        $this->withToken($key)->getJson($api.'/reports?from='.$date.'&to='.$date)->assertOk()->assertJsonPath('data.alerts.resolved', 1)->assertJsonPath('data.alerts.active', 1)->assertJsonPath('data.mtta.samples', 1)->assertJsonPath('data.mtta.seconds', 30)->assertJsonPath('data.mttr.seconds', 90)->assertJsonPath('data.credit_usage', null);
        $this->getJson($api.'/reports?from=2020-01-01&to=2026-12-31')->assertUnprocessable();
        $page = $this->getJson($api.'/reports/alerts?per_page=1')->assertOk()->assertJsonCount(1, 'data')->json();
        $next = $this->getJson($api.'/reports/alerts?per_page=1&cursor='.urlencode($page['next_cursor']))->assertOk()->assertJsonCount(1, 'data')->json();
        $this->assertNotSame($page['data'][0]['id'], $next['data'][0]['id']);
        $this->getJson($api.'/reports/alerts?cursor=invalid')->assertUnprocessable();
        foreach (['deliveries', 'attempts', 'audit'] as $dataset) {
            $this->getJson($api.'/reports/'.$dataset)->assertOk()->assertJsonStructure(['data', 'next_cursor']);
        }
        $this->actingAs($owner)->get($base.'/reports')->assertOk()->assertSee('Reports');
        $export = $this->get($base.'/reports/export/alerts?from='.$date.'&to='.$date)->assertOk();
        $this->assertStringContainsString("'=dangerous formula", $export->streamedContent());

        $other = Workspace::create(['name' => 'Other']);
        $this->getJson('/api/v1/workspaces/'.$other->id.'/reports')->assertForbidden();
        $viewer = User::create(['name' => 'Viewer', 'email' => 'viewer@example.invalid', 'password' => 'test-password']);
        DB::table('memberships')->insert(['workspace_id' => $workspace->id, 'user_id' => $viewer->id, 'role' => 'viewer']);
        $this->actingAs($viewer)->get($base.'/reports')->assertForbidden();
        $this->postJson($base.'/retention', ['raw_days' => 1, 'confirm' => true])->assertForbidden();
        $this->actingAs($owner)->postJson($base.'/retention', ['raw_days' => 1])->assertUnprocessable();
        $this->post($base.'/retention', ['raw_days' => 1, 'confirm' => '1'])->assertRedirect();
        $receipt = DB::table('ingress_events')->where('external_event_id', 'report-1')->first();
        DB::table('ingress_events')->where('id', $receipt->id)->update(['received_at' => now()->subDays(2)]);
        $retention = app(Retention::class);
        $this->assertSame(1, $retention->run());
        $this->assertSame(0, $retention->run());
        $this->assertDatabaseHas('ingress_events', ['id' => $receipt->id, 'raw_encrypted' => null, 'canonical' => $receipt->canonical, 'event_key' => $receipt->event_key]);
        $this->assertDatabaseCount('ingress_events', 2);
        $this->assertDatabaseCount('alerts', 2);
        $this->assertDatabaseHas('audit_logs', ['workspace_id' => $workspace->id, 'action' => 'retention.raw_pruned']);
        $this->post($base.'/retention', ['raw_days' => null, 'confirm' => '1'])->assertRedirect();
        $this->assertDatabaseMissing('retention_settings', ['workspace_id' => $workspace->id]);
        DB::table('ingress_events')->where('external_event_id', 'report-2')->update(['received_at' => now()->subDays(3)]);
        $this->assertSame(0, $retention->run());
        $this->assertNotNull(DB::table('ingress_events')->where('external_event_id', 'report-2')->value('raw_encrypted'));
        $this->assertCount(0, $fake->calls);
    }

    public function test_content_retention_preserves_live_work_and_deduplication_and_rollups(): void
    {
        [$owner, $workspace, $source, $destination, $definition, $rule] = $this->setupPipeline();
        $fake = $this->fake();
        $definition['entry'] = 'check';
        array_unshift($definition['nodes'], ['id' => 'check', 'kind' => 'condition', 'expression' => ['op' => 'eq', 'path' => 'alert.acknowledged', 'value' => false], 'true' => 'notify', 'false' => 'end']);
        app(Rules::class)->publish($owner, $workspace->id, 'Retention graph', json_encode($definition, JSON_THROW_ON_ERROR), $rule);
        $old = now()->utc()->subDays(3)->startOfDay()->addHours(12);
        $this->travelTo($old);
        $time = '2026-12-01T10:00:00Z';
        $next = '2026-12-01T10:00:01Z';
        $this->event($source, 'closed-start', $time, overrides: ['external_alert_id' => 'closed', 'title' => 'Sensitive closed title']);
        $this->event($source, 'closed-end', $next, 'recovery', ['external_alert_id' => 'closed']);
        $this->event($source, 'active-start', $time, overrides: ['external_alert_id' => 'active', 'title' => 'Active title']);
        $this->event($source, 'pending-start', $time, overrides: ['external_alert_id' => 'pending', 'title' => 'Pending title']);
        $this->event($source, 'pending-end', $next, 'recovery', ['external_alert_id' => 'pending']);
        $closed = DB::table('alerts')->where('title', 'Sensitive closed title')->first();
        $active = DB::table('alerts')->where('title', 'Active title')->first();
        $pending = DB::table('alerts')->where('title', 'Pending title')->first();
        DB::table('deliveries')->where('alert_id', $pending->id)->update(['state' => 'queued']);
        $receipt = DB::table('ingress_events')->where('external_event_id', 'closed-start')->first();
        $this->travelTo($old->copy()->addDays(3));
        $base = '/api/v1/workspaces/'.$workspace->id;
        $keys = app(ApiKeys::class);
        $read = $keys->issue($owner, $workspace->id, 'Reports read', 1, ['reports:read']);
        $manage = $keys->issue($owner, $workspace->id, 'Reports management', 1, ['reports:read', 'reports:write', 'retention:write', 'simulator:run']);
        $this->withToken($read)->postJson($base.'/retention/content', ['content_days' => 1, 'confirm' => true])->assertForbidden();
        $this->getJson($base.'/retention')->assertOk()->assertJsonPath('data.content_days', null);
        $retention = app(ContentRetention::class);
        $this->assertSame(['alerts' => 0, 'events' => 0], $retention->run());
        $this->withToken($manage)->postJson($base.'/retention/content', ['content_days' => 1])->assertUnprocessable();
        $this->postJson($base.'/retention/content', ['content_days' => 1, 'confirm' => true])->assertOk()->assertJsonPath('data.content_days', 1);
        $this->assertSame(['alerts' => 1, 'events' => 2], $retention->run());
        $this->assertDatabaseHas('alerts', ['id' => $closed->id, 'title' => '[Content expired]', 'state' => 'resolved']);
        $this->assertNotNull(DB::table('alerts')->where('id', $closed->id)->value('content_pruned_at'));
        $this->assertDatabaseHas('deliveries', ['alert_id' => $closed->id, 'payload' => '{}']);
        $this->assertDatabaseHas('policy_decisions', ['alert_id' => $closed->id, 'event' => '{}']);
        $this->assertDatabaseHas('ingress_events', ['id' => $receipt->id, 'canonical' => '{}', 'raw_encrypted' => null, 'event_key' => $receipt->event_key, 'payload_hash' => $receipt->payload_hash]);
        $this->assertDatabaseHas('alerts', ['id' => $active->id, 'title' => 'Active title', 'content_pruned_at' => null]);
        $this->assertDatabaseHas('alerts', ['id' => $pending->id, 'title' => 'Pending title', 'content_pruned_at' => null]);
        $this->assertDatabaseHas('ingress_events', ['external_event_id' => 'active-start', 'content_pruned_at' => null]);
        $this->assertDatabaseHas('ingress_events', ['external_event_id' => 'pending-start', 'content_pruned_at' => null]);
        $this->assertSame(['alerts' => 0, 'events' => 0], $retention->run());
        $this->assertDatabaseCount('ingress_events', 5);
        $this->assertDatabaseCount('alerts', 3);
        $this->assertDatabaseCount('deliveries', 3);
        $this->assertDatabaseHas('audit_logs', ['workspace_id' => $workspace->id, 'action' => 'retention.content_pruned']);
        $this->travel(61)->seconds();
        $this->postJson($base.'/simulator', ['mode' => 'historical', 'rule_id' => $rule, 'receipt_id' => $receipt->id])->assertStatus(410)->assertJsonPath('code', 'content_expired');
        $this->postJson($base.'/simulator/replay', ['rule_id' => $rule, 'receipt_ids' => [$receipt->id]])->assertStatus(410);
        $payload = ['schema_version' => '1.0', 'event_id' => 'closed-start', 'external_alert_id' => 'closed', 'type' => 'network.bgp', 'title' => 'Sensitive closed title', 'status' => 'firing', 'occurred_at' => $time, 'severity' => 'critical', 'metadata' => ['peer_asn' => 65001]];
        $this->withToken($source['token'])->postJson('/api/v1/events/'.$source['id'], $payload)->assertOk()->assertJsonPath('data.duplicate', true)->assertJsonPath('data.id', $receipt->id);
        $this->postJson('/api/v1/events/'.$source['id'], array_replace($payload, ['title' => 'Conflict']))->assertConflict();
        $this->travel(61)->seconds();
        $day = $old->toDateString();
        $range = ['from' => $day, 'to' => $day];
        $this->withToken($read)->postJson($base.'/reports/rollups', $range)->assertForbidden();
        $this->withToken($manage)->postJson($base.'/reports/rollups', $range)->assertOk()->assertJsonPath('data.days', 1);
        $this->getJson($base.'/reports/rollups?from='.$day.'&to='.$day)->assertOk()->assertJsonPath('data.0.day', $day)->assertJsonPath('data.0.summary.alerts.resolved', 2)->assertJsonPath('data.0.summary.alerts.active', 1);
        $this->postJson($base.'/reports/rollups', $range)->assertOk();
        $this->assertDatabaseCount('report_rollups', 1);
        app(Rollups::class)->daily();
        $this->assertDatabaseHas('report_rollups', ['workspace_id' => $workspace->id, 'day' => now()->utc()->subDay()->toDateString()]);
        $this->travel(61)->seconds();
        $today = now()->utc()->toDateString();
        $this->postJson($base.'/reports/rollups', ['from' => $today, 'to' => $today])->assertUnprocessable();
        $other = Workspace::create(['name' => 'Isolated']);
        $this->getJson('/api/v1/workspaces/'.$other->id.'/reports/rollups')->assertForbidden();
        $this->postJson($base.'/retention/content', ['content_days' => null, 'confirm' => true])->assertOk();
        $this->assertDatabaseMissing('content_retention_settings', ['workspace_id' => $workspace->id]);
        DB::table('deliveries')->where('alert_id', $pending->id)->update(['state' => 'cancelled']);
        $this->assertSame(['alerts' => 0, 'events' => 0], $retention->run());
        $this->actingAs($owner)->get('/workspaces/'.$workspace->id.'/reports')->assertOk()->assertSee('Reports');
        $this->assertCount(0, $fake->calls);
    }

    public function test_stateful_sandbox_replay_and_authorized_live_test(): void
    {
        [$owner, $workspace, $source, $destination, $definition, $rule] = $this->setupPipeline();
        $fake = $this->fake();
        $definition['nodes'] = [['id' => 'delay', 'kind' => 'delay', 'seconds' => 60, 'next' => 'notify'], ['id' => 'notify', 'kind' => 'notification', 'destinations' => [$destination], 'next' => 'end', 'template' => ['webhook' => '{"title": {{json event.title}}}']], ['id' => 'end', 'kind' => 'finish']];
        $definition['entry'] = 'delay';
        app(Rules::class)->publish($owner, $workspace->id, 'Replay', json_encode($definition, JSON_THROW_ON_ERROR), $rule);
        $this->freezeSecond();
        $this->event($source, 'first', '2026-12-08T10:00:00Z');
        $this->travel(1)->seconds();
        $this->event($source, 'repeat', '2026-12-08T10:00:01Z');
        $this->travel(1)->seconds();
        $this->event($source, 'recovery', '2026-12-08T10:00:02Z', 'recovery');
        $this->travel(1)->seconds();
        $this->event($source, 'stale', '2026-12-08T10:00:01Z');
        $this->travel(1)->seconds();
        $this->event($source, 'reopen', '2026-12-08T10:00:04Z');
        $ids = DB::table('ingress_events')->orderBy('received_at')->orderBy('id')->pluck('id')->all();
        $path = '/workspaces/'.$workspace->id.'/simulator';
        $this->actingAs($owner)->postJson($path.'/replay', ['rule_id' => $rule, 'receipt_ids' => array_reverse($ids)])->assertOk()->assertJsonPath('data.trace.0.outcome', 'opened')->assertJsonPath('data.trace.1.outcome', 'deduplicated')->assertJsonPath('data.trace.2.outcome', 'resolved')->assertJsonPath('data.trace.3.outcome', 'stale')->assertJsonPath('data.trace.4.outcome', 'opened')->assertJsonPath('data.generations.0.occurrences', 2)->assertJsonPath('data.generations.0.state', 'resolved')->assertJsonPath('data.generations.0.steps.0.outcome', 'cancelled_on_resolved')->assertJsonPath('data.generations.1.state', 'active')->assertJsonPath('data.external_sends', 0);
        $this->assertDatabaseCount('alerts', 2);
        $this->assertDatabaseCount('deliveries', 2);
        $this->assertCount(0, $fake->calls);
        $this->assertDatabaseCount('destination_probes', 0);
        $event = ['schema_version' => '1.0', 'event_id' => 'simulation-1', 'external_alert_id' => 'bgp-edge-1', 'type' => 'network.bgp', 'title' => 'BGP down', 'status' => 'firing', 'occurred_at' => '2026-12-08T10:00:00Z', 'severity' => 'critical', 'metadata' => ['peer_asn' => 65001]];
        $input = ['mode' => 'canonical', 'rule_id' => $rule, 'revision' => 2, 'payload' => json_encode($event, JSON_THROW_ON_ERROR)];
        $step = $this->postJson($path, $input)->assertOk()->json('data.steps.0');
        $live = $input + ['destination_id' => $destination, 'step_key' => $step['key'], 'preview_sha256' => $step['preview_sha256']];
        $this->postJson($path.'/live', $live)->assertUnprocessable();
        $live += ['confirm_send' => true, 'confirm_cost_unknown' => true];
        $this->postJson($path.'/live', $live)->assertUnprocessable();
        DB::table('destinations')->where('id', $destination)->update(['verified_at' => now()]);
        $this->postJson($path.'/live', array_replace($live, ['preview_sha256' => str_repeat('a', 64)]))->assertConflict();
        $this->travel(61)->seconds();
        $keys = app(ApiKeys::class);
        $key = $keys->issue($owner, $workspace->id, 'Dry only', 1, ['simulator:run']);
        $api = '/api/v1'.$path;
        $this->withToken($key)->postJson($api.'/live', $live)->assertForbidden();
        $test = $this->postJson($path.'/live', $live)->assertAccepted()->assertJsonPath('data.maximum_sends', 1)->json('data.id');
        $this->assertDatabaseHas('destination_probes', ['id' => $test, 'purpose' => 'simulation', 'state' => 'queued']);
        $this->assertCount(0, $fake->calls);
        $this->postJson($path.'/live', $live)->assertTooManyRequests();
        $this->assertSame(1, app(DestinationProbes::class)->relay());
        $this->assertCount(1, $fake->calls);
        $this->assertSame(['simulation' => true, 'test_id' => $test, 'preview' => ['title' => 'BGP down']], $fake->calls[0][2]['rendered']['json']);
        $this->assertDatabaseHas('destination_probes', ['id' => $test, 'state' => 'accepted', 'simulation_encrypted' => null]);
        $this->getJson($path.'/live/'.$test)->assertOk()->assertJsonPath('data.state', 'accepted');
        $this->assertSame(0, app(DestinationProbes::class)->relay());
        $this->assertDatabaseCount('alerts', 2);
        $this->assertDatabaseCount('deliveries', 2);
        $this->assertDatabaseHas('audit_logs', ['action' => 'simulation.live_requested']);
    }

    public function test_simulator_projects_branches_without_live_side_effects(): void
    {
        [$owner, $workspace, $source, $destination, $definition, $rule] = $this->setupPipeline();
        $fake = $this->fake();
        $definition['nodes'] = [
            ['id' => 'notify', 'kind' => 'notification', 'destinations' => [$destination], 'next' => 'wait', 'template' => ['webhook' => '{"title": {{json event.title}}}']],
            ['id' => 'wait', 'kind' => 'delay', 'seconds' => 60, 'next' => 'check'],
            ['id' => 'check', 'kind' => 'condition', 'expression' => ['path' => 'alert.acknowledged', 'op' => 'eq', 'value' => false], 'true' => 'escalate', 'false' => 'end'],
            ['id' => 'escalate', 'kind' => 'notification', 'destinations' => [$destination], 'next' => 'end'],
            ['id' => 'end', 'kind' => 'finish'],
        ];
        app(Rules::class)->publish($owner, $workspace->id, 'Simulator', json_encode($definition, JSON_THROW_ON_ERROR), $rule);
        $path = '/workspaces/'.$workspace->id.'/simulator';
        $event = ['schema_version' => '1.0', 'event_id' => 'simulation-1', 'external_alert_id' => 'bgp-edge-1', 'type' => 'network.bgp', 'title' => 'BGP down', 'status' => 'firing', 'occurred_at' => '2026-12-08T10:00:00Z', 'severity' => 'critical', 'metadata' => ['peer_asn' => 65001]];
        $input = ['mode' => 'canonical', 'rule_id' => $rule, 'payload' => json_encode($event, JSON_THROW_ON_ERROR)];
        Queue::fake();
        $this->actingAs($owner)->get($path)->assertOk()->assertSee('Simulator');
        $this->postJson($path, $input)->assertOk()->assertJsonPath('data.outcome', 'would_open')->assertJsonPath('data.revision', 2)->assertJsonPath('data.match.matched', true)->assertJsonPath('data.decisions.0.outcome', 'true')->assertJsonPath('data.steps.0.preview', '{"title":"BGP down"}')->assertJsonPath('data.steps.1.outcome', 'would_send')->assertJsonPath('data.external_sends', 0)->assertJsonPath('data.estimated_cost', null);
        $this->postJson($path, $input + ['ack_after_seconds' => 30])->assertOk()->assertJsonPath('data.decisions.0.outcome', 'false')->assertJsonPath('data.steps.1.outcome', 'branch_not_selected');
        $this->postJson($path, $input + ['silenced_for_seconds' => 120])->assertOk()->assertJsonPath('data.steps.0.outcome', 'would_defer');
        $this->postJson($path, $input + ['revision' => 1])->assertOk()->assertJsonPath('data.revision', 1)->assertJsonCount(1, 'data.steps');
        $this->postJson($path, array_replace($input, ['payload' => json_encode(array_replace($event, ['severity' => 'info']))]))->assertOk()->assertJsonPath('data.outcome', 'not_matched')->assertJsonCount(0, 'data.steps');
        $this->postJson($path, array_replace($input, ['payload' => 'invalid']))->assertUnprocessable();
        $this->postJson($path, array_replace($input, ['mode' => 'source']))->assertOk()->assertJsonPath('data.adapter_revision', 'native:1.0');
        $this->assertCount(0, $fake->calls);
        Queue::assertNothingPushed();
        foreach (['alerts', 'alert_identities', 'deliveries', 'delivery_attempts', 'policy_decisions', 'ingress_events', 'outbox_messages', 'rule_evaluations', 'alert_groups'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertDatabaseHas('destinations', ['id' => $destination, 'next_send_at' => null]);
    }

    public function test_historical_preview_is_scoped_and_does_not_replay_live_ingress(): void
    {
        [$owner, $workspace, $source, , , $rule] = $this->setupPipeline();
        $fake = $this->fake();
        $this->event($source, 'historical', '2026-12-08T10:00:00Z');
        $receipt = DB::table('ingress_events')->first();
        $input = ['mode' => 'historical', 'rule_id' => $rule, 'receipt_id' => $receipt->id];
        $api = '/api/v1/workspaces/'.$workspace->id.'/simulator';
        $keys = app(ApiKeys::class);
        $read = $keys->issue($owner, $workspace->id, 'Read', 1, ['events:read']);
        $preview = $keys->issue($owner, $workspace->id, 'Preview', 1, ['simulator:run']);
        $this->withToken($read)->postJson($api, $input)->assertForbidden();
        Queue::fake();
        $this->withToken($preview)->postJson($api, $input)->assertOk()->assertJsonPath('data.input_mode', 'historical')->assertJsonPath('data.outcome', 'would_open')->assertJsonPath('data.event.event_id', 'historical')->assertJsonPath('data.external_sends', 0);
        $this->assertDatabaseCount('alerts', 1);
        $this->assertDatabaseCount('ingress_events', 1);
        $this->assertDatabaseCount('deliveries', 1);
        $this->assertDatabaseCount('delivery_attempts', 0);
        $this->assertCount(0, $fake->calls);
        Queue::assertNothingPushed();
        $other = Workspace::create(['name' => 'Other']);
        DB::table('memberships')->insert(['workspace_id' => $other->id, 'user_id' => $owner->id, 'role' => 'owner']);
        $otherKey = $keys->issue($owner, $other->id, 'Other preview', 1, ['simulator:run']);
        $this->withToken($otherKey)->postJson($api, $input)->assertForbidden();
        $this->postJson('/api/v1/workspaces/'.$other->id.'/simulator', $input)->assertNotFound();
        $viewer = User::create(['name' => 'Viewer', 'email' => 'viewer@example.invalid', 'password' => 'test-password']);
        DB::table('memberships')->insert(['workspace_id' => $workspace->id, 'user_id' => $viewer->id, 'role' => 'viewer']);
        $this->actingAs($viewer)->postJson('/workspaces/'.$workspace->id.'/simulator', $input)->assertForbidden();
    }

    public function test_developer_inventory_and_write_scopes_are_isolated(): void
    {
        [$owner, $workspace, $source, $destination, $definition, $rule] = $this->setupPipeline();
        $base = '/api/v1/workspaces/'.$workspace->id;
        $keys = app(ApiKeys::class);
        $read = $keys->issue($owner, $workspace->id, 'Reader', 1, ['sources:read', 'events:read', 'rules:read', 'configuration:read', 'alerts:read']);
        $write = $keys->issue($owner, $workspace->id, 'Writer', 1, ['sources:write', 'events:write', 'rules:write', 'alerts:write']);
        $this->getJson($base.'/sources')->assertUnauthorized();
        $this->withToken($read)->getJson($base.'/sources?per_page=1')->assertOk()->assertJsonPath('per_page', 1)->assertJsonPath('data.0.id', $source['id'])->assertDontSee($source['token'])->assertJsonMissingPath('data.0.token_hash');
        $this->getJson($base.'/sources?per_page=101')->assertUnprocessable();
        $this->getJson($base.'/destinations/'.$destination)->assertOk()->assertJsonMissingPath('data.configuration')->assertDontSee('https://example.invalid/alerts');
        foreach (['providers', 'schedules', 'contacts', 'groups', 'rotations', 'templates', 'events', 'rules'] as $resource) {
            $this->getJson($base.'/'.$resource)->assertOk()->assertJsonStructure(['data', 'total', 'per_page']);
        }
        $this->getJson($base.'/rules/'.$rule.'/versions')->assertOk()->assertJsonPath('data.0.definition.entry', 'notify');
        $this->postJson($base.'/sources', ['name' => 'Manual', 'transport' => 'manual'])->assertForbidden();
        $this->withToken($write)->getJson($base.'/sources')->assertForbidden();
        $manual = $this->postJson($base.'/sources', ['name' => 'Manual', 'transport' => 'manual'])->assertCreated()->assertJsonPath('data.token', null)->json('data.id');
        $this->postJson($base.'/sources', ['name' => 'External', 'transport' => 'native'])->assertCreated()->assertJsonStructure(['data' => ['id', 'token', 'transport']]);
        $definition['sources'] = [$manual];
        $definition['match'] = ['op' => 'eq', 'path' => 'type', 'value' => 'manual.alert'];
        $definition['actions'] = ['acknowledge' => ['owner'], 'silence' => ['owner']];
        $this->postJson($base.'/rules', ['name' => 'Manual', 'definition' => $definition])->assertCreated()->assertJsonPath('data.active_revision', 1);
        $event = ['event_id' => 'manual-api-1', 'external_alert_id' => 'incident-api', 'type' => 'manual.alert', 'title' => 'API alert', 'severity' => 'critical', 'status' => 'firing', 'occurred_at' => '2026-12-08T10:00:00Z'];
        $path = $base.'/sources/'.$manual.'/manual';
        $receipt = $this->postJson($path, $event)->assertAccepted()->json('data.id');
        $this->postJson($path, $event)->assertOk()->assertJsonPath('data.duplicate', true);
        $this->assertSame(1, app(OutboxRelay::class)->run());
        $alert = DB::table('alerts')->first()->id;
        $actions = $base.'/alerts/'.$alert.'/actions/';
        $this->withToken($read)->getJson($base.'/events/'.$receipt)->assertOk()->assertJsonMissingPath('data.raw_encrypted')->assertJsonMissingPath('data.canonical');
        $this->postJson($actions.'acknowledge')->assertForbidden();
        $this->withToken($write)->postJson($actions.'silence', [])->assertUnprocessable();
        $this->postJson($actions.'silence', ['minutes' => 10])->assertOk();
        $this->postJson($actions.'unsilence')->assertOk()->assertJsonPath('data.silenced_until', null);
        $this->postJson($actions.'acknowledge')->assertOk();
        $this->postJson($actions.'resolve')->assertOk()->assertJsonPath('data.state', 'resolved');
        $this->assertDatabaseHas('deliveries', ['alert_id' => $alert, 'state' => 'cancelled']);
        $other = Workspace::create(['name' => 'Other']);
        $this->postJson('/api/v1/workspaces/'.$other->id.'/sources', ['name' => 'Wrong', 'transport' => 'manual'])->assertForbidden();
        $this->withToken($read)->getJson('/api/v1/workspaces/'.$other->id.'/sources')->assertForbidden();
        DB::table('api_keys')->where('token_hash', hash('sha256', $write))->update(['revoked_at' => now()]);
        $this->withToken($write)->postJson($path, $event)->assertUnauthorized();
    }

    public function test_destination_verification_and_verified_contact_routing(): void
    {
        [$owner, $workspace, , $destination] = $this->setupPipeline();
        $fake = $this->fake();
        $probes = app(DestinationProbes::class);
        $directory = app(Directory::class);
        $contact = $directory->save($owner, $workspace->id, 'contact', ['name' => 'Verified only', 'members' => [$destination], 'require_verified' => true]);
        $this->assertSame([], $directory->destinations($workspace->id, 'contact', $contact, now()));
        $path = '/workspaces/'.$workspace->id.'/destinations/'.$destination;
        $this->actingAs($owner)->postJson($path.'/probe')->assertUnprocessable();
        $this->post($path.'/probe', ['confirm_send' => '1'])->assertRedirect();
        $this->postJson($path.'/probe', ['confirm_send' => '1'])->assertStatus(429);
        $probe = DB::table('destination_probes')->first();
        $this->assertSame('queued', $probe->state);
        $this->assertSame(1, $probes->relay());
        $this->assertCount(1, $fake->calls);
        $this->assertMatchesRegularExpression('/^Verification code: [0-9]{8}$/D', $fake->calls[0][2]['event']['message']);
        $code = substr($fake->calls[0][2]['event']['message'], -8);
        $this->assertDatabaseHas('destination_probes', ['id' => $probe->id, 'state' => 'accepted', 'challenge_encrypted' => null]);
        $probes->send($workspace->id, $probe->id);
        $this->assertCount(1, $fake->calls);
        $wrong = $code === '00000000' ? '11111111' : '00000000';
        $this->postJson($path.'/verify', ['verification_code' => $wrong])->assertUnprocessable();
        $this->assertDatabaseHas('destination_probes', ['id' => $probe->id, 'failed_checks' => 1]);
        $viewer = User::create(['name' => 'Viewer', 'email' => 'viewer@example.invalid', 'password' => 'test-password']);
        DB::table('memberships')->insert(['workspace_id' => $workspace->id, 'user_id' => $viewer->id, 'role' => 'viewer']);
        $this->actingAs($viewer)->postJson($path.'/verify', ['verification_code' => $code])->assertForbidden();
        $this->actingAs($owner)->post($path.'/verify', ['verification_code' => $code])->assertRedirect();
        $this->postJson($path.'/verify', ['verification_code' => $code])->assertUnprocessable();
        $this->assertDatabaseHas('destination_probes', ['id' => $probe->id, 'state' => 'verified', 'challenge_hash' => null]);
        $this->assertSame([$destination], $directory->destinations($workspace->id, 'contact', $contact, now()));
        $this->assertDatabaseCount('deliveries', 0);
        $this->get('/workspaces/'.$workspace->id.'/channels')->assertOk()->assertDontSee($code);
    }

    public function test_gateway_receipt_replay_and_provider_scope(): void
    {
        [$owner, $workspace, $source, , $definition, $rule] = $this->setupPipeline();
        $this->fake(new Outcome('accepted', providerId: 'message-123'));
        $providers = app(ProviderInstances::class);
        $config = ['name' => 'SMS', 'channel' => 'sms', 'token' => str_repeat('x', 32), 'endpoint' => 'https://gateway.example.invalid/send', 'interval_seconds' => 1];
        $id = $providers->create($owner, $workspace->id, $config);
        $other = $providers->create($owner, $workspace->id, $config);
        $destination = app(Destinations::class)->create($owner, $workspace->id, ['name' => 'SMS', 'channel' => 'sms', 'provider_instance_id' => $id, 'target' => '+12025550123', 'interval_seconds' => 1]);
        $definition['nodes'][0]['destinations'] = [$destination];
        app(Rules::class)->publish($owner, $workspace->id, 'Receipts', json_encode($definition, JSON_THROW_ON_ERROR), $rule);
        $this->event($source, 'receipt', '2026-12-08T10:00:00Z');
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $delivery = DB::table('deliveries')->first();
        $receipts = app(Receipts::class);
        $token = $receipts->rotate($owner, $workspace->id, $id);
        $otherToken = $receipts->rotate($owner, $workspace->id, $other);
        $path = '/api/v1/provider-receipts/'.$id;
        $event = ['event_id' => 'receipt-1', 'delivery_id' => $delivery->id, 'provider_id' => 'message-123', 'state' => 'delivered'];
        $this->withToken($otherToken)->postJson($path, $event)->assertUnauthorized();
        $this->postJson('/api/v1/provider-receipts/'.$other, $event)->assertConflict();
        $this->withToken($token)->postJson($path, $event)->assertAccepted();
        $this->postJson($path, $event)->assertOk()->assertJsonPath('data.duplicate', true);
        $this->postJson($path, array_replace($event, ['state' => 'failed']))->assertConflict();
        $this->postJson($path, array_replace($event, ['event_id' => 'receipt-2', 'state' => 'failed']))->assertConflict();
        $this->assertDatabaseHas('delivery_attempts', ['delivery_id' => $delivery->id, 'state' => 'accepted', 'receipt_state' => 'delivered']);
        $this->assertDatabaseCount('provider_receipts', 1);
        $reportKey = app(ApiKeys::class)->issue($owner, $workspace->id, 'Receipt report', 1, ['reports:read']);
        $this->withToken($reportKey)->getJson('/api/v1/workspaces/'.$workspace->id.'/reports')->assertOk()->assertJsonPath('data.receipts.delivered', 1);
        $this->withToken($token);
        $this->assertSame(1, DB::table('alert_timeline')->where('action', 'delivery.receipt')->count());
        $new = $receipts->rotate($owner, $workspace->id, $id);
        $this->postJson($path, $event)->assertUnauthorized();
        $this->withToken($new)->postJson($path, $event)->assertOk();
    }

    public function test_signed_acknowledgement_link_requires_permission_and_is_single_use(): void
    {
        [$owner, $workspace, $source, , $definition, $rule] = $this->setupPipeline();
        $fake = $this->fake();
        $destination = app(Destinations::class)->create($owner, $workspace->id, ['name' => 'Telegram', 'channel' => 'telegram', 'target' => '12345', 'token' => '123456:'.str_repeat('x', 32), 'interval_seconds' => 1]);
        $definition['actions'] = ['acknowledge' => ['owner']];
        $definition['nodes'][0]['destinations'] = [$destination];
        $definition['nodes'][0]['interactive'] = true;
        app(Rules::class)->publish($owner, $workspace->id, 'Interactive', json_encode($definition, JSON_THROW_ON_ERROR), $rule);
        $this->event($source, 'interactive', '2026-12-08T10:00:00Z');
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $url = $fake->calls[0][2]['action_url'];
        $this->assertStringContainsString('Acknowledge: '.$url, ChannelRegistry::message($fake->calls[0][2]));
        $viewer = User::create(['name' => 'Viewer', 'email' => 'viewer@example.invalid', 'password' => 'test-password']);
        DB::table('memberships')->insert(['workspace_id' => $workspace->id, 'user_id' => $viewer->id, 'role' => 'viewer']);
        $this->actingAs($viewer)->post($url)->assertForbidden();
        $this->assertDatabaseCount('used_action_links', 0);
        $this->actingAs($owner)->get($url)->assertOk();
        $this->assertDatabaseHas('alerts', ['acknowledged_at' => null]);
        $this->post($url.'&tampered=1')->assertForbidden();
        $this->post($url)->assertRedirect();
        $this->post($url)->assertConflict();
        $this->assertDatabaseHas('alerts', ['acknowledged_by' => $owner->id, 'state' => 'active']);
        $this->assertDatabaseCount('used_action_links', 1);
        $this->travel(25)->hours();
        $this->post($url)->assertForbidden();
    }

    public function test_contact_group_rotation_override_and_rule_recipient(): void
    {
        [$owner, $workspace, $source, $first, $definition, $rule] = $this->setupPipeline();
        $directory = app(Directory::class);
        $second = app(Destinations::class)->create($owner, $workspace->id, ['name' => 'Second', 'channel' => 'webhook', 'target' => 'https://example.invalid/second', 'interval_seconds' => 1]);
        $a = $directory->save($owner, $workspace->id, 'contact', ['name' => 'First', 'members' => [$first]]);
        $b = $directory->save($owner, $workspace->id, 'contact', ['name' => 'Second', 'members' => [$first, $second]]);
        $g = $directory->save($owner, $workspace->id, 'group', ['name' => 'Team', 'members' => [$a, $b]]);
        $this->assertEqualsCanonicalizing([$first, $second], $directory->destinations($workspace->id, 'group', $g, now()));
        $this->travelTo(now()->startOfMinute());
        $r = $directory->save($owner, $workspace->id, 'rotation', ['name' => 'Duty', 'members' => [$a, $b], 'starts_at' => now()->toIso8601String(), 'shift_seconds' => 60, 'timezone' => 'Europe/Sofia']);
        $this->assertSame([$first], $directory->destinations($workspace->id, 'rotation', $r, now()));
        $this->assertEqualsCanonicalizing([$first, $second], $directory->destinations($workspace->id, 'rotation', $r, now()->addMinute()));
        $path = '/workspaces/'.$workspace->id;
        $override = ['contact_id' => $a, 'starts_at' => now()->addMinute()->toIso8601String(), 'ends_at' => now()->addMinutes(2)->toIso8601String()];
        $this->actingAs($owner)->post($path.'/rotations/'.$r.'/overrides', $override)->assertRedirect();
        $this->postJson($path.'/rotations/'.$r.'/overrides', $override)->assertUnprocessable();
        $this->assertSame([$first], $directory->destinations($workspace->id, 'rotation', $r, now()->addMinute()));
        unset($definition['nodes'][0]['destinations']);
        $definition['nodes'][0]['recipient'] = ['kind' => 'rotation', 'id' => $r];
        $definition['nodes'][0]['repeat'] = ['count' => 2, 'interval_seconds' => 60];
        app(Rules::class)->publish($owner, $workspace->id, 'Rotation', json_encode($definition, JSON_THROW_ON_ERROR), $rule);
        $this->event($source, 'rotation', '2026-12-08T10:00:00Z');
        $this->assertDatabaseCount('deliveries', 2);
        $this->assertSame(2, DB::table('deliveries')->where('destination_id', $first)->count());
        $directory->save($owner, $workspace->id, 'contact', ['name' => 'First edited', 'members' => [$second]], $a);
        $this->assertSame(2, DB::table('deliveries')->where('destination_id', $first)->count());
        $this->get($path.'/directory')->assertOk()->assertSee('Duty')->assertSee('Europe\\/Sofia');
        $other = Workspace::create(['name' => 'Other']);
        DB::table('memberships')->insert(['workspace_id' => $other->id, 'user_id' => $owner->id, 'role' => 'owner']);
        $this->postJson('/workspaces/'.$other->id.'/directory/contact', ['name' => 'Cross tenant', 'members' => [$first]])->assertUnprocessable();
        $this->postJson('/workspaces/'.$other->id.'/directory/group', ['name' => 'Cross tenant', 'members' => [$a]])->assertUnprocessable();
        $viewer = User::create(['name' => 'Viewer', 'email' => 'viewer@example.invalid', 'password' => 'test-password']);
        DB::table('memberships')->insert(['workspace_id' => $workspace->id, 'user_id' => $viewer->id, 'role' => 'viewer']);
        $this->actingAs($viewer)->get($path.'/directory')->assertForbidden();
        $this->postJson($path.'/directory/contact', ['name' => 'Denied', 'members' => [$first]])->assertForbidden();
    }

    public function test_shared_provider_rate_limit_pause_and_credential_rotation(): void
    {
        [$owner, $workspace, $source, , $definition, $rule] = $this->setupPipeline();
        $fake = $this->fake();
        $providers = app(ProviderInstances::class);
        $old = str_repeat('old', 10);
        $new = str_repeat('new', 10);
        $endpoint = 'https://gateway.example.invalid/send';
        $id = $providers->create($owner, $workspace->id, ['name' => 'Shared SMS', 'channel' => 'sms', 'token' => $old, 'endpoint' => $endpoint, 'interval_seconds' => 10]);
        $first = app(Destinations::class)->create($owner, $workspace->id, ['name' => 'First', 'channel' => 'sms', 'provider_instance_id' => $id, 'target' => '+12025550123', 'interval_seconds' => 1]);
        $second = app(Destinations::class)->create($owner, $workspace->id, ['name' => 'Second', 'channel' => 'sms', 'provider_instance_id' => $id, 'target' => '+12025550124', 'interval_seconds' => 1]);
        $this->assertSame(['target' => '+12025550123'], json_decode(Crypt::decryptString(DB::table('destinations')->where('id', $first)->value('configuration')), true));
        $this->assertStringNotContainsString($old, DB::table('provider_instances')->where('id', $id)->value('configuration'));
        $definition['nodes'][0]['destinations'] = [$first, $second];
        app(Rules::class)->publish($owner, $workspace->id, 'Shared SMS', json_encode($definition, JSON_THROW_ON_ERROR), $rule);
        $this->event($source, 'shared', '2026-12-07T10:00:00Z');
        $this->assertSame(2, app(DeliveryRelay::class)->run());
        $this->assertCount(1, $fake->calls);
        $this->assertSame($old, $fake->calls[0][1]['token']);
        $this->assertDatabaseHas('delivery_attempts', ['provider_instance_id' => $id, 'provider_revision' => 1, 'state' => 'accepted']);
        $path = '/workspaces/'.$workspace->id.'/providers';
        $this->actingAs($owner)->get($path)->assertOk()->assertSee('Shared SMS')->assertDontSee($old)->assertDontSee($endpoint);
        $this->post($path.'/'.$id.'/rotate', ['token' => $new, 'endpoint' => $endpoint])->assertRedirect();
        $this->assertDatabaseHas('provider_instances', ['id' => $id, 'revision' => 2]);
        $this->travel(9)->seconds();
        $this->assertSame(0, app(DeliveryRelay::class)->run());
        $this->post($path.'/'.$id.'/toggle')->assertRedirect();
        $this->travel(1)->seconds();
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $this->assertCount(1, $fake->calls);
        $this->assertDatabaseHas('deliveries', ['state' => 'queued', 'attempt_count' => 0]);
        $this->post($path.'/'.$id.'/toggle')->assertRedirect();
        $this->post($path.'/'.$id.'/configure', ['name' => 'Updated', 'interval_seconds' => 20])->assertRedirect();
        $this->travel(60)->seconds();
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $this->assertCount(2, $fake->calls);
        $this->assertSame($new, $fake->calls[1][1]['token']);
        $this->assertDatabaseHas('delivery_attempts', ['provider_instance_id' => $id, 'provider_revision' => 2, 'state' => 'accepted']);
        $this->assertSame(2, DB::table('deliveries')->where('state', 'accepted')->count());
        $this->assertDatabaseHas('provider_instances', ['id' => $id, 'name' => 'Updated', 'interval_seconds' => 20]);
        $other = Workspace::create(['name' => 'Other']);
        DB::table('memberships')->insert(['workspace_id' => $other->id, 'user_id' => $owner->id, 'role' => 'owner']);
        $this->postJson('/workspaces/'.$other->id.'/destinations', ['name' => 'Wrong workspace', 'channel' => 'sms', 'provider_instance_id' => $id, 'target' => '+12025550125', 'interval_seconds' => 1])->assertUnprocessable();
        $this->postJson('/workspaces/'.$other->id.'/providers/'.$id.'/rotate', ['token' => $old, 'endpoint' => $endpoint])->assertNotFound();
        $this->postJson('/workspaces/'.$workspace->id.'/destinations', ['name' => 'Wrong channel', 'channel' => 'call', 'provider_instance_id' => $id, 'target' => '+12025550125', 'interval_seconds' => 1])->assertUnprocessable();
        $viewer = User::create(['name' => 'Viewer', 'email' => 'viewer@example.invalid', 'password' => 'test-password']);
        DB::table('memberships')->insert(['workspace_id' => $workspace->id, 'user_id' => $viewer->id, 'role' => 'viewer']);
        $this->actingAs($viewer)->get($path)->assertForbidden();
        $this->postJson($path.'/'.$id.'/toggle')->assertForbidden();
    }

    public function test_gateway_queue_is_isolated(): void
    {
        [$owner, $workspace, $source, , $definition, $rule] = $this->setupPipeline();
        $destination = app(Destinations::class)->create($owner, $workspace->id, ['name' => 'Gateway', 'channel' => 'call', 'target' => '+12025550123', 'endpoint' => 'https://gateway.example.invalid/send', 'token' => str_repeat('x', 32), 'interval_seconds' => 1]);
        $definition['nodes'][0]['destinations'] = [$destination];
        app(Rules::class)->publish($owner, $workspace->id, 'Call', json_encode($definition, JSON_THROW_ON_ERROR), $rule);
        $this->event($source, 'call', '2026-12-07T10:00:00Z');
        Queue::fake();
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        Queue::assertPushedOn('delivery-gateway', SendDelivery::class);
    }

    public function test_gateway_destination_and_diagnostics_are_scoped_and_redacted(): void
    {
        [$owner, $workspace, $source, , $definition, $rule] = $this->setupPipeline();
        $fake = $this->fake();
        $path = '/workspaces/'.$workspace->id;
        $token = str_repeat('secret', 8);
        $endpoint = 'https://gateway.example.invalid/send';
        $target = '+12025550123';
        $this->actingAs($owner)->post($path.'/destinations', ['name' => 'SMS', 'channel' => 'sms', 'token' => $token, 'endpoint' => $endpoint, 'target' => $target, 'interval_seconds' => 1])->assertRedirect();
        $destination = DB::table('destinations')->where('channel', 'sms')->first();
        $this->assertStringNotContainsString($token, $destination->configuration);
        $definition['nodes'][0]['destinations'] = [$destination->id];
        $definition['nodes'][0]['template'] = ['sms' => '{{ event.title }}'];
        app(Rules::class)->publish($owner, $workspace->id, 'SMS', json_encode($definition, JSON_THROW_ON_ERROR), $rule);
        $this->event($source, 'sms', '2026-12-07T10:00:00Z');
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $this->assertSame('sms', $fake->calls[0][0]);
        $this->assertSame(['endpoint' => $endpoint, 'token' => $token, 'target' => $target], $fake->calls[0][1]);
        $this->assertSame(['body' => 'BGP down'], $fake->calls[0][2]['rendered']);
        $this->get($path.'/channels')->assertOk()->assertSee('stored_not_live_verified')->assertSee('accepted')->assertDontSee($token)->assertDontSee($endpoint)->assertDontSee($target);
        $other = Workspace::create(['name' => 'Other']);
        $this->get('/workspaces/'.$other->id.'/channels')->assertForbidden();
        $this->assertCount(1, $fake->calls);
    }

    public function test_optional_recovery_notification_is_independent_of_firing_delivery(): void
    {
        [$owner, $workspace, $source, $destination, $definition, $rule] = $this->setupPipeline();
        $fake = $this->fake();
        $definition['resolve']['recovery_destinations'] = [$destination];
        $definition['resolve']['recovery_template'] = ['webhook' => '{"state": {{json event.status}}, "alert": {{json alert.id}}}'];
        app(Rules::class)->publish($owner, $workspace->id, 'Recovery notification', json_encode($definition, JSON_THROW_ON_ERROR), $rule);
        $this->event($source, 'first', '2026-12-07T10:00:00Z');
        $this->event($source, 'recovered', '2026-12-07T10:01:00Z', 'recovery');
        $this->assertDatabaseHas('alerts', ['state' => 'resolved']);
        $this->assertDatabaseHas('deliveries', ['phase' => 'firing', 'state' => 'cancelled']);
        $this->assertDatabaseHas('deliveries', ['phase' => 'recovery', 'state' => 'queued']);
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $this->assertDatabaseHas('deliveries', ['phase' => 'recovery', 'state' => 'accepted']);
        $this->assertCount(1, $fake->calls);
        $this->assertSame('recovery', $fake->calls[0][2]['rendered']['json']['state']);
        $this->assertSame(0, app(DeliveryRelay::class)->run());
    }

    public function test_template_revision_preview_render_and_rollback(): void
    {
        [$owner, $workspace, $source, , $definition, $rule] = $this->setupPipeline();
        $fake = $this->fake();
        $templates = app(Templates::class);
        $original = ['webhook' => '{"title": {{json event.title}}, "ack": {{json alert.acknowledged}}}', 'telegram' => '{{#if group.count}}{{#each group.members}}{{ item.title }};{{/each}}{{else}}{{ event.title }}{{/if}} {{date event.occurred_at date UTC}}'];
        $version = $templates->publish($owner, $workspace->id, 'Network', $original);
        $definition['nodes'][0]['template_version_id'] = $version;
        app(Rules::class)->publish($owner, $workspace->id, 'Template', json_encode($definition, JSON_THROW_ON_ERROR), $rule);
        $family = DB::table('templates')->first();
        $templates->publish($owner, $workspace->id, 'Network', ['webhook' => '{"changed":true}'], $family->id);
        $base = '/workspaces/'.$workspace->id;
        $context = ['event' => ['title' => 'BGP "down"', 'occurred_at' => '2026-12-07T10:00:00Z'], 'alert' => ['acknowledged' => false], 'group' => ['count' => 2, 'members' => [['title' => 'one'], ['title' => 'two']]]];
        $this->actingAs($owner)->postJson($base.'/templates/preview', ['definition' => json_encode($original), 'context' => json_encode($context), 'channel' => 'webhook'])->assertOk()->assertJsonPath('data.json.title', 'BGP "down"');
        $this->postJson($base.'/templates/preview', ['definition' => json_encode($original), 'context' => json_encode($context), 'channel' => 'telegram'])->assertOk()->assertJsonPath('data.body', 'one;two; 2026-12-07');
        $this->assertDatabaseCount('deliveries', 0);
        $this->event($source, 'template', '2026-12-07T10:00:00Z');
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $this->assertSame(['title' => 'BGP down', 'ack' => false], $fake->calls[0][2]['rendered']['json']);
        $this->assertArrayNotHasKey('template', $fake->calls[0][2]);
        $this->get($base.'/rules/'.$rule.'/history')->assertOk();
        $this->post($base.'/rules/'.$rule.'/rollback', ['revision' => 1])->assertRedirect();
        $this->assertDatabaseHas('rules', ['id' => $rule, 'active_revision' => 3]);
        $this->assertDatabaseCount('rule_versions', 3);
        $this->assertSame(2, (int) DB::table('rule_versions')->where('id', DB::table('alerts')->first()->rule_version_id)->value('revision'));
        $other = Workspace::create(['name' => 'Other']);
        $this->get('/workspaces/'.$other->id.'/templates')->assertForbidden();
        $this->postJson($base.'/templates/preview', ['definition' => '{"telegram":"{{ system.exec }}"}', 'context' => '{}', 'channel' => 'telegram'])->assertUnprocessable();
    }

    public function test_runtime_condition_branch_is_durable_and_acknowledgement_aware(): void
    {
        [$owner, $workspace, $source, $destination, $definition, $rule] = $this->setupPipeline();
        $fake = $this->fake();
        $definition['actions'] = ['acknowledge' => ['owner']];
        $definition['nodes'] = [
            ['id' => 'notify', 'kind' => 'notification', 'destinations' => [$destination], 'next' => 'wait'],
            ['id' => 'wait', 'kind' => 'delay', 'seconds' => 60, 'next' => 'check'],
            ['id' => 'check', 'kind' => 'condition', 'expression' => ['path' => 'alert.acknowledged', 'op' => 'eq', 'value' => false], 'true' => 'escalate', 'false' => 'end'],
            ['id' => 'escalate', 'kind' => 'notification', 'destinations' => [$destination], 'next' => 'end'],
            ['id' => 'end', 'kind' => 'finish'],
        ];
        app(Rules::class)->publish($owner, $workspace->id, 'Branch', json_encode($definition, JSON_THROW_ON_ERROR), $rule);
        $this->event($source, 'first', '2026-12-07T10:00:00Z');
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $this->assertDatabaseHas('deliveries', ['state' => 'blocked']);
        $alert = DB::table('alerts')->first();
        $this->actingAs($owner)->post('/workspaces/'.$workspace->id.'/alerts/'.$alert->id.'/actions/acknowledge')->assertRedirect();
        $this->travel(61)->seconds();
        $relay = app(PolicyRelay::class);
        $this->assertSame(1, $relay->run());
        $this->assertSame(0, $relay->run());
        $this->assertDatabaseHas('policy_decisions', ['state' => 'false']);
        $this->assertSame(0, app(DeliveryRelay::class)->run());
        $this->event($source, 'second', '2026-12-07T10:00:01Z', overrides: ['external_alert_id' => 'other']);
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $this->travel(61)->seconds();
        $this->assertSame(1, $relay->run());
        $this->assertDatabaseHas('policy_decisions', ['state' => 'true']);
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $this->assertCount(3, $fake->calls);
    }

    public function test_grouped_delivery_preserves_member_identity_and_recovery(): void
    {
        [$owner, $workspace, $source, , $definition, $rule] = $this->setupPipeline();
        $fake = $this->fake();
        $definition['grouping'] = ['paths' => ['labels.dc'], 'window_seconds' => 60];
        app(Rules::class)->publish($owner, $workspace->id, 'Group', json_encode($definition, JSON_THROW_ON_ERROR), $rule);
        $this->travelTo(now()->setSecond(0));
        foreach (['one', 'two', 'three'] as $name) {
            $this->event($source, $name, '2026-12-07T10:00:00Z', overrides: ['external_alert_id' => $name, 'labels' => ['dc' => 'NL']]);
        }
        $this->assertDatabaseCount('alert_groups', 1);
        $this->assertDatabaseCount('alerts', 3);
        $this->assertSame(0, app(DeliveryRelay::class)->run());
        $this->event($source, 'recover', '2026-12-07T10:00:01Z', 'recovery', ['external_alert_id' => 'three']);
        $this->travel(61)->seconds();
        app(DeliveryRelay::class)->run();
        $this->assertCount(1, $fake->calls);
        $this->assertSame(2, $fake->calls[0][2]['group']['count']);
        $this->assertSame(2, DB::table('deliveries')->where('state', 'accepted')->count());
        $this->assertSame(1, DB::table('deliveries')->where('state', 'cancelled')->count());
        $this->assertSame(1, DB::table('delivery_attempts')->distinct()->count('batch_key'));
        $this->assertSame(0, app(DeliveryRelay::class)->run());
    }

    public function test_conditional_resolution_and_expiry(): void
    {
        [$owner, $workspace, $source, , $definition, $rule] = $this->setupPipeline();
        $this->fake();
        $definition['resolve']['conditional'] = ['path' => 'severity', 'op' => 'eq', 'value' => 'info'];
        $definition['resolve']['expires_after_seconds'] = 60;
        app(Rules::class)->publish($owner, $workspace->id, 'Resolution', json_encode($definition, JSON_THROW_ON_ERROR), $rule);
        $this->event($source, 'first', '2026-12-07T10:00:00Z');
        $this->event($source, 'condition', '2026-12-07T10:00:01Z', overrides: ['severity' => 'info']);
        $this->assertDatabaseHas('alerts', ['state' => 'resolved']);
        $this->assertDatabaseHas('rule_evaluations', ['outcome' => 'conditional_resolution']);
        $this->event($source, 'next', '2026-12-07T10:00:02Z');
        $this->travel(61)->seconds();
        $this->assertSame(1, app(ExpireAlerts::class)->run());
        $this->assertSame(0, app(ExpireAlerts::class)->run());
        $this->assertDatabaseHas('alerts', ['state' => 'expired']);
        $this->assertSame(2, DB::table('deliveries')->where('state', 'cancelled')->count());
        $this->assertSame(0, app(DeliveryRelay::class)->run());
    }

    public function test_maintenance_and_storm_control(): void
    {
        [$owner, $workspace, $source, , $definition, $rule] = $this->setupPipeline();
        $fake = $this->fake();
        $definition['storm'] = ['max_alerts' => 1, 'window_seconds' => 120];
        app(Rules::class)->publish($owner, $workspace->id, 'Storm', json_encode($definition, JSON_THROW_ON_ERROR), $rule);
        $base = '/workspaces/'.$workspace->id.'/maintenance';
        $this->actingAs($owner)->post($base, ['name' => 'Upgrade', 'starts_at' => now()->subMinute()->utc()->format('Y-m-d\TH:i:s\Z'), 'ends_at' => now()->addMinute()->utc()->format('Y-m-d\TH:i:s\Z')])->assertRedirect();
        $this->event($source, 'first', '2026-12-07T10:00:00Z');
        $this->event($source, 'second', '2026-12-07T10:00:01Z', overrides: ['external_alert_id' => 'other']);
        $this->assertDatabaseCount('alerts', 2);
        $this->assertDatabaseHas('alerts', ['storm_suppressed' => true]);
        $this->assertDatabaseCount('deliveries', 1);
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $this->assertCount(0, $fake->calls);
        $this->assertSame(0, app(DeliveryRelay::class)->run());
        $window = DB::table('maintenance_windows')->first();
        $this->post($base.'/'.$window->id.'/toggle')->assertRedirect();
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $this->assertCount(1, $fake->calls);
    }

    public function test_failover_only_for_definitive_failure(): void
    {
        [$owner, $workspace, $source, , $definition, $rule] = $this->setupPipeline();
        $fake = $this->fake(new Outcome('permanent_failure', 'rejected'), new Outcome('accepted'), new Outcome('unknown', 'transport_uncertain'));
        $fallback = app(Destinations::class)->create($owner, $workspace->id, ['name' => 'Backup', 'channel' => 'email', 'target' => 'test@example.invalid', 'interval_seconds' => 1]);
        $definition['nodes'][0]['fallback'] = $fallback;
        $definition['priority'] = 90;
        app(Rules::class)->publish($owner, $workspace->id, 'Fallback', json_encode($definition, JSON_THROW_ON_ERROR), $rule);
        $this->event($source, 'first', '2026-12-07T10:00:00Z');
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $this->assertDatabaseHas('deliveries', ['destination_id' => $fallback, 'state' => 'queued', 'priority' => 90]);
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $this->assertDatabaseHas('deliveries', ['destination_id' => $fallback, 'state' => 'accepted']);
        $this->travel(2)->seconds();
        $this->event($source, 'second', '2026-12-07T10:00:01Z', overrides: ['external_alert_id' => 'other']);
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $this->assertDatabaseCount('deliveries', 3);
        $this->assertSame(0, app(DeliveryRelay::class)->run());
        $this->assertCount(3, $fake->calls);
    }

    public function test_delayed_escalation_repeat_and_acknowledgement(): void
    {
        [$owner, $workspace, $source, $destination, $definition, $rule] = $this->setupPipeline();
        $fake = $this->fake();
        $definition['actions'] = ['acknowledge' => ['owner', 'operator'], 'silence' => ['owner']];
        $definition['nodes'] = [
            ['id' => 'notify', 'kind' => 'notification', 'destinations' => [$destination], 'next' => 'wait'],
            ['id' => 'wait', 'kind' => 'delay', 'seconds' => 300, 'next' => 'escalate'],
            ['id' => 'escalate', 'kind' => 'notification', 'destinations' => [$destination], 'stop_on_ack' => true, 'repeat' => ['count' => 3, 'interval_seconds' => 60], 'next' => 'end'],
            ['id' => 'end', 'kind' => 'finish'],
        ];
        app(Rules::class)->publish($owner, $workspace->id, 'Policy', json_encode($definition, JSON_THROW_ON_ERROR), $rule);
        $this->travelTo(now()->startOfSecond());
        $this->event($source, 'policy-event', '2026-12-07T10:00:00Z');
        $alert = DB::table('alerts')->first();
        $this->assertDatabaseCount('deliveries', 4);
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $this->assertCount(1, $fake->calls);
        $this->travel(299)->seconds();
        $this->assertSame(0, app(DeliveryRelay::class)->run());
        $this->travel(1)->seconds();
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $this->assertCount(2, $fake->calls);
        $this->assertNotSame($fake->calls[0][3], $fake->calls[1][3]);
        $path = '/workspaces/'.$workspace->id.'/alerts/'.$alert->id.'/actions/acknowledge';
        $viewer = User::create(['name' => 'Viewer', 'email' => 'viewer@example.invalid', 'password' => 'test-password']);
        DB::table('memberships')->insert(['workspace_id' => $workspace->id, 'user_id' => $viewer->id, 'role' => 'viewer']);
        $this->actingAs($viewer)->post($path)->assertForbidden();
        $this->actingAs($owner)->post($path)->assertRedirect();
        $this->post($path)->assertRedirect();
        $this->assertDatabaseHas('alerts', ['id' => $alert->id, 'state' => 'active', 'acknowledged_by' => $owner->id]);
        $this->assertSame(2, DB::table('deliveries')->where('state', 'cancelled')->count());
        $this->assertSame(1, DB::table('alert_timeline')->where('action', 'acknowledged')->count());
        $this->travel(120)->seconds();
        $this->assertSame(0, app(DeliveryRelay::class)->run());
        $this->assertCount(2, $fake->calls);
    }

    public function test_silence_defers_only_configured_steps_and_can_be_removed(): void
    {
        [$owner, $workspace, $source, $destination, $definition, $rule] = $this->setupPipeline();
        $fake = $this->fake();
        $definition['actions'] = ['silence' => ['owner']];
        $definition['nodes'] = [
            ['id' => 'notify', 'kind' => 'notification', 'destinations' => [$destination], 'next' => 'urgent'],
            ['id' => 'urgent', 'kind' => 'notification', 'destinations' => [$destination], 'respect_silence' => false, 'next' => 'end'],
            ['id' => 'end', 'kind' => 'finish'],
        ];
        app(Rules::class)->publish($owner, $workspace->id, 'Silence', json_encode($definition, JSON_THROW_ON_ERROR), $rule);
        $this->event($source, 'silence-event', '2026-12-07T10:00:00Z');
        $alert = DB::table('alerts')->first();
        $base = '/workspaces/'.$workspace->id.'/alerts/'.$alert->id.'/actions/';
        $this->actingAs($owner)->post($base.'silence', ['minutes' => 10])->assertRedirect();
        $this->post($base.'acknowledge')->assertForbidden();
        $this->assertSame(2, app(DeliveryRelay::class)->run());
        $this->assertCount(1, $fake->calls);
        $this->assertDatabaseHas('deliveries', ['step_key' => 'urgent:0', 'state' => 'accepted']);
        $this->assertDatabaseHas('deliveries', ['step_key' => 'notify:0', 'state' => 'queued']);
        $this->assertSame(0, app(DeliveryRelay::class)->run());
        $this->travel(2)->seconds();
        $this->post($base.'unsilence')->assertRedirect();
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $this->assertDatabaseHas('deliveries', ['step_key' => 'notify:0', 'state' => 'accepted']);
        $this->assertCount(2, $fake->calls);
        $this->assertDatabaseHas('alerts', ['id' => $alert->id, 'silenced_until' => null]);
    }

    public function test_graph_rejects_cycles_unreachable_nodes_and_invalid_actions(): void
    {
        [$owner, $workspace, , , $definition] = $this->setupPipeline();
        $path = '/workspaces/'.$workspace->id.'/rules';
        $bad = $definition;
        $bad['nodes'][0]['next'] = 'notify';
        $this->actingAs($owner)->postJson($path, ['name' => 'Cycle', 'definition' => json_encode($bad)])->assertUnprocessable();
        $bad = $definition;
        $bad['nodes'][] = ['id' => 'unused', 'kind' => 'finish'];
        $this->postJson($path, ['name' => 'Unused', 'definition' => json_encode($bad)])->assertUnprocessable();
        $bad = $definition;
        $bad['actions'] = ['acknowledge' => ['viewer']];
        $this->postJson($path, ['name' => 'Viewer', 'definition' => json_encode($bad)])->assertUnprocessable();
        $bad = $definition;
        $bad['nodes'][0]['repeat'] = ['count' => 500, 'interval_seconds' => 10];
        $this->postJson($path, ['name' => 'Repeat', 'definition' => json_encode($bad)])->assertUnprocessable();
        $this->assertDatabaseCount('rule_versions', 1);
    }

    public function test_event_to_delivery_and_recovery_with_pinned_revision(): void
    {
        [$owner, $workspace, $source, $destination, $definition, $rule] = $this->setupPipeline();
        $fake = $this->fake(new Outcome('accepted', providerId: 'message-1'));
        $this->event($source, 'no-match', '2026-12-07T10:00:00Z', overrides: ['metadata' => ['peer_asn' => '65001']]);
        $this->assertDatabaseCount('alerts', 0);
        $this->event($source, 'evt-1', '2026-12-07T10:01:00Z');
        $alert = DB::table('alerts')->first();
        $delivery = DB::table('deliveries')->first();
        $this->assertSame('active', $alert->state);
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        app(DispatchDelivery::class)->run($workspace->id, $delivery->id);
        $this->assertCount(1, $fake->calls);
        $this->assertDatabaseHas('deliveries', ['id' => $delivery->id, 'state' => 'accepted', 'attempt_count' => 1]);
        $this->assertDatabaseHas('delivery_attempts', ['delivery_id' => $delivery->id, 'provider_id' => 'message-1']);
        $definition['resolve']['automatic_recovery'] = false;
        app(Rules::class)->publish($owner, $workspace->id, 'BGP v2', json_encode($definition, JSON_THROW_ON_ERROR), $rule);
        $this->event($source, 'evt-2', '2026-12-07T10:03:00Z');
        $this->assertDatabaseHas('alerts', ['id' => $alert->id, 'occurrences' => 2, 'rule_version_id' => $alert->rule_version_id]);
        $this->assertDatabaseCount('deliveries', 1);
        $this->event($source, 'stale-recovery', '2026-12-07T10:02:00Z', 'recovery');
        $this->assertDatabaseHas('alerts', ['id' => $alert->id, 'state' => 'active']);
        $this->event($source, 'recovery', '2026-12-07T10:04:00Z', 'recovery', ['severity' => 'info']);
        $this->assertDatabaseHas('alerts', ['id' => $alert->id, 'state' => 'resolved']);
        $this->assertDatabaseHas('alert_timeline', ['alert_id' => $alert->id, 'action' => 'resolved']);
        $this->event($source, 'reopen', '2026-12-07T10:05:00Z');
        $this->assertDatabaseCount('alerts', 2);
        $this->assertDatabaseCount('deliveries', 2);
        $this->assertDatabaseHas('rule_evaluations', ['outcome' => 'not_matched']);
        $this->assertDatabaseHas('rule_evaluations', ['outcome' => 'stale']);
        $this->assertCount(1, $fake->calls);
    }

    public function test_retry_backoff_cancellation_and_unknown_worker_outcome(): void
    {
        [, $workspace, $source] = $this->setupPipeline();
        $fake = $this->fake(new Outcome('retryable_failure', 'rate_limited', retryAfter: 30), new Outcome('accepted'));
        $this->event($source, 'evt-1', '2026-12-07T10:00:00Z');
        $delivery = DB::table('deliveries')->first();
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $this->assertDatabaseHas('deliveries', ['id' => $delivery->id, 'state' => 'retryable_failure', 'attempt_count' => 1]);
        $this->assertSame(0, app(DeliveryRelay::class)->run());
        $this->travel(31)->seconds();
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $this->assertCount(2, $fake->calls);
        $this->assertSame($fake->calls[0][3], $fake->calls[1][3]);
        $this->assertDatabaseHas('deliveries', ['id' => $delivery->id, 'state' => 'accepted', 'attempt_count' => 2]);
        $this->event($source, 'evt-2', '2026-12-07T10:01:00Z', overrides: ['external_alert_id' => 'other']);
        $other = DB::table('deliveries')->where('id', '!=', $delivery->id)->first();
        $this->event($source, 'recovery-2', '2026-12-07T10:02:00Z', 'recovery', ['external_alert_id' => 'other']);
        $this->assertDatabaseHas('deliveries', ['id' => $other->id, 'state' => 'cancelled']);
        $this->event($source, 'evt-3', '2026-12-07T10:03:00Z', overrides: ['external_alert_id' => 'crash']);
        $crash = DB::table('deliveries')->whereNotIn('id', [$delivery->id, $other->id])->first();
        DB::table('deliveries')->where('id', $crash->id)->update(['state' => 'sending', 'attempt_count' => 1, 'lease_until' => now()->subSecond()]);
        DB::table('delivery_attempts')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $workspace->id, 'delivery_id' => $crash->id, 'number' => 1, 'state' => 'sending', 'started_at' => now()->subMinutes(3)]);
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $this->assertDatabaseHas('deliveries', ['id' => $crash->id, 'state' => 'unknown']);
        $this->assertDatabaseHas('delivery_attempts', ['delivery_id' => $crash->id, 'state' => 'unknown']);
        $this->assertSame(0, app(DeliveryRelay::class)->run());
        $this->assertCount(2, $fake->calls);
    }

    public function test_scoped_ui_api_and_manual_resolution(): void
    {
        [$owner, $workspace, $source, $destination] = $this->setupPipeline();
        $this->fake();
        $this->event($source, 'evt-1', '2026-12-07T10:00:00Z');
        $alert = DB::table('alerts')->first();
        $other = Workspace::create(['name' => 'Other']);
        $viewer = User::create(['name' => 'Viewer', 'email' => 'viewer@example.invalid', 'password' => 'test-password']);
        DB::table('memberships')->insert(['workspace_id' => $workspace->id, 'user_id' => $viewer->id, 'role' => 'viewer']);
        $base = '/workspaces/'.$workspace->id.'/alerts';
        $api = '/api/v1'.$base;
        $this->actingAs($owner)->get($base)->assertOk()->assertDontSee('https://example.invalid/alerts');
        $this->get($base.'/'.$alert->id)->assertOk();
        $eventId = DB::table('ingress_events')->first()->id;
        $this->get('/workspaces/'.$workspace->id.'/events/'.$eventId)->assertOk()->assertSee('opened');
        $this->get('/workspaces/'.$other->id.'/events/'.$eventId)->assertForbidden();
        $this->get('/workspaces/'.$other->id.'/alerts')->assertForbidden();
        $old = app(ApiKeys::class)->issue($owner, $workspace->id, 'default', 1);
        $key = app(ApiKeys::class)->issue($owner, $workspace->id, 'alerts', 1, ['alerts:read']);
        $this->withToken($old)->getJson($api)->assertForbidden();
        $this->withToken($key)->getJson($api)->assertOk()->assertJsonPath('data.0.id', $alert->id);
        $this->getJson($api.'/'.$alert->id)->assertOk()->assertJsonPath('data.alert.id', $alert->id)->assertDontSee('https://example.invalid/alerts');
        $this->getJson('/api/v1/workspaces/'.$other->id.'/alerts')->assertForbidden();
        $this->actingAs($viewer)->post($base.'/'.$alert->id.'/resolve')->assertForbidden();
        $this->post('/workspaces/'.$workspace->id.'/destinations/'.$destination.'/toggle')->assertForbidden();
        $this->actingAs($owner)->post($base.'/'.$alert->id.'/resolve')->assertRedirect();
        $this->assertDatabaseHas('alerts', ['id' => $alert->id, 'state' => 'resolved']);
        $this->assertDatabaseHas('deliveries', ['alert_id' => $alert->id, 'state' => 'cancelled']);
    }

    public function test_recovery_before_firing_and_bad_destinations(): void
    {
        [$owner, $workspace, $source] = $this->setupPipeline();
        $this->fake();
        $this->event($source, 'recover-first', '2026-12-07T10:02:00Z', 'recovery');
        $this->event($source, 'late-firing', '2026-12-07T10:01:00Z');
        $this->assertDatabaseCount('alerts', 0);
        $this->event($source, 'fresh-firing', '2026-12-07T10:03:00Z');
        $this->assertDatabaseCount('alerts', 1);
        foreach (['http://example.invalid/', 'https://127.0.0.1/', 'https://example.invalid:8443/', 'https://user@example.invalid/', 'https://example.invalid/#fragment', 'https://example.invalid\\@127.0.0.1/'] as $url) {
            $this->assertNull(HttpTransport::host($url));
        }
        foreach (['127.0.0.1', '10.0.0.1', '169.254.169.254', '100.64.0.1', '192.168.1.1', '224.0.0.1', '::1', '0.0.0.0'] as $ip) {
            $this->assertFalse(HttpTransport::publicIp($ip), $ip);
        }
        $this->assertTrue(HttpTransport::publicIp('8.8.8.8'));
        $this->assertSame('example.invalid', HttpTransport::host('https://example.invalid/test'));
        $this->actingAs($owner)->postJson('/workspaces/'.$workspace->id.'/destinations', ['name' => 'Bad', 'channel' => 'webhook', 'target' => 'http://localhost', 'interval_seconds' => 1])->assertUnprocessable();
        $this->assertSame('permanent_failure', app(ChannelProvider::class)->send('email', ['target' => 'nobody@example.invalid'], ['event' => ['severity' => 'critical', 'title' => 'Test'], 'alert_id' => 'test'], 'test')->state);
    }

    public function test_destination_rate_limit_and_retry_exhaustion(): void
    {
        [, $workspace, $source] = $this->setupPipeline();
        $fake = $this->fake(new Outcome('retryable_failure', 'dns_unavailable'), new Outcome('accepted'), new Outcome('retryable_failure', 'dns_unavailable'), new Outcome('retryable_failure', 'dns_unavailable'));
        $this->event($source, 'first', '2026-12-07T10:00:00Z');
        $this->event($source, 'second', '2026-12-07T10:00:01Z', overrides: ['external_alert_id' => 'second']);
        $this->assertSame(2, app(DeliveryRelay::class)->run());
        $this->assertCount(1, $fake->calls);
        $firstId = $fake->calls[0][3];
        $this->assertDatabaseHas('deliveries', ['id' => $firstId, 'state' => 'retryable_failure']);
        $this->travel(2)->seconds();
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $this->assertCount(2, $fake->calls);
        $this->travel(10)->seconds();
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $this->travel(21)->seconds();
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $this->assertDatabaseHas('deliveries', ['id' => $firstId, 'state' => 'permanent_failure', 'attempt_count' => 3]);
        $this->assertSame(0, app(DeliveryRelay::class)->run());
        $this->assertCount(4, $fake->calls);
    }

    public function test_real_redis_delivery_enqueue_loss_and_duplicate_worker(): void
    {
        if (getenv('ALARMER_INFRA_TEST') !== '1') {
            $this->markTestSkipped('Requires isolated MariaDB and Redis.');
        }
        [, $workspace, $source] = $this->setupPipeline();
        $fake = $this->fake();
        $this->event($source, 'evt-1', '2026-12-07T10:00:00Z');
        $delivery = DB::table('deliveries')->first();
        config(['queue.default' => 'redis']);
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $job = Queue::connection('redis')->pop('delivery');
        $this->assertNotNull($job);
        $job->delete();
        $this->assertSame(0, app(DeliveryRelay::class)->run());
        DB::table('deliveries')->where('id', $delivery->id)->update(['lease_until' => now()->subSecond()]);
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $this->assertSame(0, Artisan::call('queue:work', ['connection' => 'redis', '--queue' => 'delivery', '--once' => true, '--sleep' => 0]));
        $this->assertDatabaseHas('deliveries', ['id' => $delivery->id, 'state' => 'accepted']);
        Queue::connection('redis')->push(new SendDelivery($workspace->id, $delivery->id), '', 'delivery');
        $this->assertSame(0, Artisan::call('queue:work', ['connection' => 'redis', '--queue' => 'delivery', '--once' => true, '--sleep' => 0]));
        $this->assertCount(1, $fake->calls);
        $this->assertDatabaseCount('delivery_attempts', 1);
    }

    public function test_managed_provider_catalog_global_rate_and_reassignment(): void
    {
        [$owner, $workspace] = $this->setupPipeline();
        $fake = $this->fake();
        $token = str_repeat('managed-secret-', 3);
        $endpoint = 'https://gateway.example.invalid/send';
        $profile = ['name' => 'Managed SMS', 'channel' => 'sms', 'version' => 1, 'interval_seconds' => 10, 'configuration' => ['endpoint' => $endpoint, 'token' => $token]];
        config(['alarmer.managed_providers' => ['global-sms' => $profile]]);
        $providers = app(ProviderInstances::class);
        $destinations = app(Destinations::class);
        $input = ['name' => 'Managed', 'channel' => 'sms', 'managed_key' => 'global-sms', 'interval_seconds' => 1];
        $first = $providers->create($owner, $workspace->id, $input);
        $other = Workspace::create(['name' => 'Other']);
        DB::table('memberships')->insert(['workspace_id' => $other->id, 'user_id' => $owner->id, 'role' => 'owner']);
        $second = $providers->create($owner, $other->id, $input);
        $a = $destinations->create($owner, $workspace->id, ['name' => 'Existing', 'channel' => 'sms', 'target' => '+12025550123', 'endpoint' => $endpoint, 'token' => str_repeat('old', 12), 'interval_seconds' => 1]);
        DB::table('destinations')->where('id', $a)->update(['verified_at' => now()]);
        $destinations->assign($owner, $workspace->id, $a, $first);
        $this->assertDatabaseHas('destinations', ['id' => $a, 'provider_instance_id' => $first, 'verified_at' => null]);
        $this->assertSame(['target' => '+12025550123'], json_decode(Crypt::decryptString(DB::table('destinations')->where('id', $a)->value('configuration')), true));
        $b = $destinations->create($owner, $other->id, ['name' => 'Other', 'channel' => 'sms', 'provider_instance_id' => $second, 'target' => '+12025550124', 'interval_seconds' => 1]);
        $this->actingAs($owner)->get('/workspaces/'.$workspace->id.'/providers')->assertOk()->assertSee('Managed SMS')->assertDontSee($token)->assertDontSee($endpoint);
        $this->postJson('/workspaces/'.$workspace->id.'/destinations/'.$a.'/assign-provider', ['provider_instance_id' => $second])->assertUnprocessable();
        $probes = app(DestinationProbes::class);
        $pa = $probes->issue($owner, $workspace->id, $a);
        $pb = $probes->issue($owner, $other->id, $b);
        $probes->send($workspace->id, $pa);
        $probes->send($other->id, $pb);
        $this->assertCount(1, $fake->calls);
        $this->assertSame($token, $fake->calls[0][1]['token']);
        $this->assertDatabaseHas('destination_probes', ['id' => $pb, 'state' => 'queued']);
        $this->travel(10)->seconds();
        $probes->send($other->id, $pb);
        $this->assertCount(2, $fake->calls);
        $this->assertSame($token, $fake->calls[1][1]['token']);
        $profile['version'] = 2;
        config(['alarmer.managed_providers' => ['global-sms' => $profile]]);
        $this->assertFalse(ManagedProfiles::active(DB::table('provider_instances')->where('id', $first)->first()));
        $providers->rotate($owner, $workspace->id, $first, []);
        $this->assertDatabaseHas('provider_instances', ['id' => $first, 'managed_version' => 2, 'revision' => 2]);
        $this->assertDatabaseCount('managed_provider_slots', 1);
    }

    public function test_installation_managed_smtp_only(): void
    {
        [$owner, $workspace] = $this->setupPipeline();
        $fake = $this->fake();
        config(['mail.mailers.noc' => ['transport' => 'smtp', 'host' => 'smtp.example.invalid', 'port' => 587], 'alarmer.managed_providers' => ['noc-email' => ['name' => 'NOC mail', 'channel' => 'email', 'version' => 1, 'interval_seconds' => 1, 'configuration' => ['mailer' => 'noc', 'from' => 'noc@example.invalid']]]]);
        $this->actingAs($owner)->postJson('/workspaces/'.$workspace->id.'/providers', ['name' => 'Untrusted', 'channel' => 'email', 'interval_seconds' => 1, 'mailer' => 'evil'])->assertUnprocessable();
        $id = app(ProviderInstances::class)->create($owner, $workspace->id, ['name' => 'NOC', 'channel' => 'email', 'managed_key' => 'noc-email', 'interval_seconds' => 1]);
        $destination = app(Destinations::class)->create($owner, $workspace->id, ['name' => 'Email', 'channel' => 'email', 'provider_instance_id' => $id, 'target' => 'operator@example.invalid', 'interval_seconds' => 1]);
        $probes = app(DestinationProbes::class);
        $probe = $probes->issue($owner, $workspace->id, $destination);
        $probes->send($workspace->id, $probe);
        $this->assertCount(1, $fake->calls);
        $this->assertSame(['mailer' => 'noc', 'from' => 'noc@example.invalid', 'target' => 'operator@example.invalid'], $fake->calls[0][1]);
        $this->assertDatabaseHas('destination_probes', ['id' => $probe, 'state' => 'accepted']);
    }

    public function test_real_redis_gateway_worker_isolation(): void
    {
        if (getenv('ALARMER_INFRA_TEST') !== '1') {
            $this->markTestSkipped('Requires isolated MariaDB and Redis.');
        }
        [$owner, $workspace, $source, , $definition, $rule] = $this->setupPipeline();
        $fake = $this->fake();
        $destination = app(Destinations::class)->create($owner, $workspace->id, ['name' => 'SMS', 'channel' => 'sms', 'target' => '+12025550123', 'endpoint' => 'https://gateway.example.invalid/send', 'token' => str_repeat('x', 32), 'interval_seconds' => 1]);
        $definition['nodes'][0]['destinations'] = [$destination];
        app(Rules::class)->publish($owner, $workspace->id, 'Gateway worker', json_encode($definition, JSON_THROW_ON_ERROR), $rule);
        $this->event($source, 'gateway-worker', '2026-12-08T10:00:00Z');
        config(['queue.default' => 'redis']);
        $this->assertSame(1, app(DeliveryRelay::class)->run());
        $this->assertSame(0, Artisan::call('queue:work', ['connection' => 'redis', '--queue' => 'delivery', '--once' => true, '--sleep' => 0]));
        $this->assertCount(0, $fake->calls);
        $this->assertSame(0, Artisan::call('queue:work', ['connection' => 'redis', '--queue' => 'delivery-gateway', '--once' => true, '--sleep' => 0]));
        $this->assertCount(1, $fake->calls);
        $this->assertDatabaseHas('deliveries', ['destination_id' => $destination, 'state' => 'accepted']);
    }
}
