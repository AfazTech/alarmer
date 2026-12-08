<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Adapters\Application\Adapters;
use App\Modules\Adapters\Domain\Presets;
use App\Modules\Delivery\Application\Destinations;
use App\Modules\Identity\Application\InitializeOwner;
use App\Modules\Identity\Infrastructure\Workspace;
use App\Modules\Ingestion\Application\OutboxRelay;
use App\Modules\Ingestion\Application\Sources;
use App\Modules\Rules\Application\Rules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class InboundChannelsTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $owner = app(InitializeOwner::class)->execute('Owner', 'owner@example.invalid', 'test-password-123', 'Personal');

        return [$owner, Workspace::firstOrFail()];
    }

    private function rule(User $owner, string $workspace, string $source, string $type): void
    {
        $destination = app(Destinations::class)->create($owner, $workspace, ['name' => 'Webhook', 'channel' => 'webhook', 'target' => 'https://example.invalid/alerts', 'interval_seconds' => 1]);
        app(Rules::class)->publish($owner, $workspace, 'Inbound', json_encode([
            'schema_version' => '1.0', 'sources' => [$source], 'match' => ['op' => 'eq', 'path' => 'type', 'value' => $type],
            'identity' => ['external_alert_id'], 'entry' => 'notify', 'nodes' => [['id' => 'notify', 'kind' => 'notification', 'destinations' => [$destination], 'next' => 'end'], ['id' => 'end', 'kind' => 'finish']],
            'resolve' => ['automatic_recovery' => true, 'manual' => true], 'retry' => ['max_attempts' => 1, 'backoff_seconds' => 10],
        ], JSON_THROW_ON_ERROR));
    }

    public function test_native_telegram_webhook_checks_secret_and_deduplicates_updates(): void
    {
        [$owner, $workspace] = $this->fixture();
        $source = app(Sources::class)->create($owner, $workspace->id, 'Telegram', 'telegram');
        $this->rule($owner, $workspace->id, $source['id'], 'message.telegram');
        $path = '/api/v1/telegram-updates/'.$source['id'];
        $update = ['update_id' => 101, 'message' => ['message_id' => 7, 'chat' => ['id' => -10012345], 'from' => ['id' => 12345], 'date' => 1796716800, 'text' => 'Link down']];
        $this->postJson($path, $update)->assertUnauthorized();
        $this->withToken($source['token'])->postJson($path, $update)->assertUnauthorized();
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => $source['token']];
        $receipt = $this->postJson($path, $update, $headers)->assertAccepted()->json('data.id');
        $this->postJson($path, $update, $headers)->assertOk()->assertJsonPath('data.duplicate', true);
        $this->postJson($path, ['update_id' => 102, 'callback_query' => ['id' => 'unsupported']], $headers)->assertOk()->assertJsonPath('data.ignored', true);
        $this->assertDatabaseCount('ingress_events', 1);
        $this->assertDatabaseHas('ingress_events', ['id' => $receipt, 'external_event_id' => 'telegram:101', 'adapter_revision' => 'telegram:1.0']);
        $canonical = json_decode(DB::table('ingress_events')->where('id', $receipt)->value('canonical'), true);
        $this->assertSame('12345', $canonical['metadata']['sender']);
        $this->assertSame('-10012345', $canonical['metadata']['conversation_id']);
        $this->assertSame(1, app(OutboxRelay::class)->run());
        $this->assertDatabaseCount('deliveries', 1);
        app(Sources::class)->rotate($owner, $workspace->id, $source['id']);
        $this->postJson($path, $update, $headers)->assertUnauthorized();
    }

    public function test_all_relay_channels_authentication_deduplication_and_routing(): void
    {
        [$owner, $workspace] = $this->fixture();
        $message = ['schema_version' => '1.0', 'message_id' => 'message-1', 'sender' => 'sender', 'recipient' => 'recipient', 'subject' => 'Link down', 'body' => 'Peer offline', 'occurred_at' => '2026-12-08T10:00:00Z', 'conversation_id' => 'thread-1'];
        foreach (['email', 'telegram', 'bale', 'sms'] as $channel) {
            $source = app(Sources::class)->create($owner, $workspace->id, $channel, $channel);
            $path = '/api/v1/inbound/'.$channel.'/'.$source['id'];
            $this->rule($owner, $workspace->id, $source['id'], 'message.'.$channel);
            $this->withToken('invalid')->postJson($path, $message)->assertUnauthorized();
            $this->withToken($source['token'])->postJson('/api/v1/events/'.$source['id'], $message)->assertUnauthorized();
            $this->postJson('/api/v1/inbound/'.($channel === 'email' ? 'sms' : 'email').'/'.$source['id'], $message)->assertUnauthorized();
            $receipt = $this->postJson($path, $message)->assertAccepted()->json('data.id');
            $this->postJson($path, $message)->assertOk()->assertJsonPath('data.id', $receipt)->assertJsonPath('data.duplicate', true);
            $this->postJson($path, array_replace($message, ['body' => 'Different content']))->assertConflict();
            $this->postJson($path, array_replace($message, ['message_id' => 'bad', 'occurred_at' => 'invalid']))->assertUnprocessable();
            $canonical = json_decode(DB::table('ingress_events')->where('id', $receipt)->value('canonical'), true);
            $this->assertSame($channel.':message-1', $canonical['event_id']);
            $this->assertSame('sender', $canonical['metadata']['sender']);
            $this->assertSame('info', $canonical['severity']);
            $this->assertDatabaseHas('ingress_events', ['id' => $receipt, 'adapter_revision' => $channel.':1.0']);
            $this->assertSame(1, app(OutboxRelay::class)->run());
            $this->assertDatabaseHas('alerts', ['workspace_id' => $workspace->id, 'title' => 'Link down', 'state' => 'active']);
            app(Sources::class)->toggle($owner, $workspace->id, $source['id']);
            $this->postJson($path, $message)->assertUnauthorized();
        }
        $this->assertDatabaseCount('ingress_events', 4);
        $this->assertDatabaseCount('alerts', 4);
        $this->assertDatabaseCount('deliveries', 4);
    }

    public function test_channel_custom_adapter_and_token_rotation(): void
    {
        [$owner, $workspace] = $this->fixture();
        $source = app(Sources::class)->create($owner, $workspace->id, 'SMS', 'sms');
        $adapters = app(Adapters::class);
        $version = $adapters->publish($owner, $workspace->id, 'Mapped', Presets::zabbix());
        $adapters->bind($owner, $workspace->id, $source['id'], $version);
        $path = '/api/v1/inbound/sms/'.$source['id'];
        $rotated = app(Sources::class)->rotate($owner, $workspace->id, $source['id']);
        $this->withToken($source['token'])->postJson($path, json_decode(Presets::sample(), true))->assertUnauthorized();
        $this->withToken($rotated['token'])->postJson($path, json_decode(Presets::sample(), true))->assertAccepted();
        $this->assertDatabaseHas('ingress_events', ['adapter_revision' => $version, 'external_event_id' => '10254']);
    }

    public function test_manual_event_permissions_replay_audit_and_recovery(): void
    {
        [$owner, $workspace] = $this->fixture();
        $base = '/workspaces/'.$workspace->id.'/sources';
        $this->actingAs($owner)->post($base, ['name' => 'Manual', 'transport' => 'manual'])->assertRedirect();
        $source = DB::table('sources')->first();
        $this->rule($owner, $workspace->id, $source->id, 'manual.alert');
        $path = $base.'/'.$source->id.'/manual';
        $event = ['event_id' => 'manual-1', 'external_alert_id' => 'incident-1', 'type' => 'manual.alert', 'title' => 'Maintenance issue', 'severity' => 'critical', 'status' => 'firing', 'occurred_at' => '2026-12-08T10:00:00Z'];
        $this->get($path)->assertOk()->assertSee('ManualEvent');
        $this->postJson($base.'/'.$source->id.'/rotate')->assertUnprocessable();
        $this->withToken('als_'.str_repeat('a', 64))->postJson('/api/v1/events/'.$source->id, $event)->assertUnauthorized();
        $viewer = User::create(['name' => 'Viewer', 'email' => 'viewer@example.invalid', 'password' => 'test-password']);
        $operator = User::create(['name' => 'Operator', 'email' => 'operator@example.invalid', 'password' => 'test-password']);
        foreach ([[$viewer, 'viewer'], [$operator, 'operator']] as [$user, $role]) {
            DB::table('memberships')->insert(['workspace_id' => $workspace->id, 'user_id' => $user->id, 'role' => $role]);
        }
        $this->actingAs($viewer)->get($path)->assertForbidden();
        $this->postJson($path, $event)->assertForbidden();
        $this->actingAs($operator)->get($path)->assertOk();
        $this->post($path, $event)->assertRedirect();
        $this->post($path, $event)->assertRedirect();
        $this->postJson($path, array_replace($event, ['title' => 'Changed']))->assertConflict();
        $this->assertDatabaseCount('ingress_events', 1);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'manual_event.submitted')->where('actor_id', $operator->id)->count());
        $this->assertDatabaseHas('ingress_events', ['adapter_revision' => 'manual:1.0']);
        $this->assertSame(1, app(OutboxRelay::class)->run());
        $this->assertDatabaseHas('alerts', ['state' => 'active']);
        $this->post($path, array_replace($event, ['event_id' => 'manual-2', 'status' => 'recovery', 'occurred_at' => '2026-12-08T10:01:00Z']))->assertRedirect();
        $this->assertSame(1, app(OutboxRelay::class)->run());
        $this->assertDatabaseHas('alerts', ['state' => 'resolved']);
        $this->assertDatabaseHas('deliveries', ['state' => 'cancelled']);
        $other = Workspace::create(['name' => 'Other']);
        DB::table('memberships')->insert(['workspace_id' => $other->id, 'user_id' => $operator->id, 'role' => 'operator']);
        $this->postJson('/workspaces/'.$other->id.'/sources/'.$source->id.'/manual', $event)->assertNotFound();
        app(Sources::class)->toggle($owner, $workspace->id, $source->id);
        $this->postJson($path, $event)->assertNotFound();
    }
}
