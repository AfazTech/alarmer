<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Adapters\Application\Adapters;
use App\Modules\Adapters\Domain\Mapping;
use App\Modules\Adapters\Domain\Presets;
use App\Modules\Identity\Application\InitializeOwner;
use App\Modules\Identity\Infrastructure\Workspace;
use App\Modules\Ingestion\Application\OutboxRelay;
use App\Modules\Ingestion\Application\Sources;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AdapterTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $owner = app(InitializeOwner::class)->execute('Owner', 'owner@example.invalid', 'test-password-123', 'Personal');
        $space = Workspace::firstOrFail();

        return [$owner, $space, app(Sources::class)->create($owner, $space->id, 'Zabbix', 'webhook')];
    }

    public function test_builtin_preview_publish_and_pinned_ingress(): void
    {
        [$owner, $space, $source] = $this->fixture();
        $base = '/workspaces/'.$space->id;
        $definition = Presets::zabbix();
        $sample = json_decode(Presets::sample(), true, flags: JSON_THROW_ON_ERROR);
        $this->actingAs($owner)->postJson($base.'/adapters/preview', ['definition' => $definition, 'payload' => Presets::sample()])->assertOk()->assertJsonPath('data.severity', 'critical')->assertJsonPath('data.status', 'firing');
        $this->assertDatabaseCount('ingress_events', 0);
        $this->assertDatabaseCount('outbox_messages', 0);
        $this->assertDatabaseCount('adapter_versions', 0);
        $this->post($base.'/adapters', ['name' => 'Zabbix', 'definition' => $definition])->assertRedirect();
        $first = DB::table('adapter_versions')->first();
        $this->get($base.'/adapters/'.$first->id.'/export')->assertOk()->assertHeader('Content-Type', 'application/json');
        $this->post($base.'/sources/'.$source['id'].'/adapter', ['version' => $first->id])->assertRedirect();
        $url = '/api/v1/webhooks/'.$source['id'];
        $this->withToken($source['token'])->postJson($url, $sample)->assertAccepted();
        $event = DB::table('ingress_events')->first();
        $this->assertSame($first->id, $event->adapter_revision);
        $canonical = json_decode($event->canonical, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('10254', $canonical['event_id']);
        $this->assertSame('critical', $canonical['severity']);
        $second = app(Adapters::class)->publish($owner, $space->id, 'Zabbix', str_replace('zabbix.trigger', 'zabbix.custom', $definition), $first->adapter_id);
        $this->assertDatabaseHas('adapter_versions', ['id' => $second, 'revision' => 2]);
        $this->assertSame($first->definition, DB::table('adapter_versions')->where('id', $first->id)->value('definition'));
        $this->postJson($url, $sample)->assertOk()->assertJsonPath('data.duplicate', true);
        $this->post($base.'/sources/'.$source['id'].'/adapter', ['version' => $second])->assertRedirect();
        $this->postJson($url, $sample)->assertConflict();
        $sample['event_id'] = '10255';
        $sample['value'] = '0';
        $this->postJson($url, $sample)->assertAccepted();
        $this->assertDatabaseHas('ingress_events', ['external_event_id' => '10255', 'adapter_revision' => $second]);
        $this->assertSame(2, app(OutboxRelay::class)->run());
        $this->assertDatabaseHas('ingress_events', ['id' => $event->id, 'adapter_revision' => $first->id, 'state' => 'normalized']);
    }

    public function test_invalid_mappings_and_workspace_isolation(): void
    {
        [$owner, $space, $source] = $this->fixture();
        $base = '/workspaces/'.$space->id;
        $other = Workspace::create(['name' => 'Other']);
        $version = app(Adapters::class)->publish($owner, $space->id, 'Zabbix', Presets::zabbix());
        $foreign = User::create(['name' => 'Foreign', 'email' => 'foreign@example.invalid', 'password' => 'test-password']);
        DB::table('memberships')->insert(['workspace_id' => $other->id, 'user_id' => $foreign->id, 'role' => 'owner']);
        $otherSource = app(Sources::class)->create($foreign, $other->id, 'Other', 'webhook');
        $this->actingAs($foreign)->get($base.'/adapters')->assertForbidden();
        $this->get('/workspaces/'.$other->id.'/adapters/'.$version.'/export')->assertNotFound();
        $this->post('/workspaces/'.$other->id.'/sources/'.$otherSource['id'].'/adapter', ['version' => $version])->assertNotFound();
        $this->actingAs($owner)->postJson($base.'/adapters/preview', ['definition' => '{}', 'payload' => '{}'])->assertUnprocessable();
        $native = app(Sources::class)->create($owner, $space->id, 'Native', 'native');
        $this->postJson($base.'/sources/'.$native['id'].'/adapter', ['version' => $version])->assertUnprocessable();
        $this->post($base.'/sources/'.$source['id'].'/adapter', ['version' => $version])->assertRedirect();
        $this->withToken($source['token'])->postJson('/api/v1/webhooks/'.$source['id'], ['event_id' => 1])->assertUnprocessable();
        $this->assertDatabaseCount('ingress_events', 0);
        $this->assertDatabaseCount('outbox_messages', 0);
        $this->post($base.'/sources/'.$source['id'].'/adapter', ['version' => ''])->assertRedirect();
        $this->assertDatabaseCount('source_adapter_bindings', 0);
    }

    public function test_non_finite_numbers_are_rejected(): void
    {
        $this->expectException(ValidationException::class);
        Mapping::object('{"value":1e309}', 'payload');
    }

    public function test_custom_paths_defaults_regex_and_typed_values(): void
    {
        $definition = '{"version":1,"fields":{"event_id":{"path":"$.items[0].id","convert":"string"},"title":{"path":"$.items[0].title","regex":"BGP ([A-Z]+)"},"type":{"constant":"network.bgp"},"status":{"path":"$.active","convert":"boolean","values":[{"from":true,"to":"firing"},{"from":false,"to":"recovery"}]},"occurred_at":{"path":"$.time","convert":"unix_seconds"},"severity":{"path":"$.severity","default":"warning"},"metadata":{"constant":{"test":true}}}}';
        $event = Mapping::apply($definition, '{"items":[{"id":12,"title":"BGP DOWN"}],"active":"1","time":1796637600}');
        $this->assertSame('12', $event['event_id']);
        $this->assertSame('DOWN', $event['title']);
        $this->assertSame('warning', $event['severity']);
        $this->assertSame('firing', $event['status']);
        $this->assertTrue($event['metadata']->test);
        $this->expectException(ValidationException::class);
        Mapping::definition(str_replace('$.items[0].id', '$..id', $definition));
    }
}
