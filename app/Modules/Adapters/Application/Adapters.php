<?php

namespace App\Modules\Adapters\Application;

use App\Contracts\WorkspaceAuthorization;
use App\Models\User;
use App\Modules\Adapters\Domain\Mapping;
use App\Modules\Identity\Application\Audit;
use App\Modules\Identity\Domain\MembershipRole;
use App\Modules\Ingestion\Domain\CanonicalEvent;
use App\Modules\Ingestion\Domain\InboundMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Adapters
{
    public function __construct(private WorkspaceAuthorization $access, private Audit $audit) {}

    public function publish(User $actor, string $workspace, string $name, string $definition, ?string $family = null): string
    {
        $this->authorize($actor, $workspace);
        $definition = CanonicalEvent::stableJson(Mapping::definition($definition));
        validator(['name' => $name], ['name' => 'required|string|max:100'])->validate();

        return DB::transaction(function () use ($actor, $workspace, $name, $definition, $family): string {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $this->authorize($actor, $workspace);
            if ($family === null) {
                $family = (string) Str::ulid();
                DB::table('adapters')->insert(['id' => $family, 'workspace_id' => $workspace, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
            } else {
                $existing = DB::table('adapters')->where('workspace_id', $workspace)->where('id', $family)->lockForUpdate()->first();
                abort_unless($existing, 404);
                $family = $existing->id;
            }
            $revision = 1 + (int) DB::table('adapter_versions')->where('workspace_id', $workspace)->where('adapter_id', $family)->max('revision');
            $id = (string) Str::ulid();
            DB::table('adapter_versions')->insert(['id' => $id, 'workspace_id' => $workspace, 'adapter_id' => $family, 'revision' => $revision, 'definition' => $definition, 'created_at' => now()]);
            $this->audit->record($workspace, $actor->id, 'adapter.published', ['adapter_id' => $family, 'version_id' => $id, 'revision' => $revision]);

            return $id;
        }, 3);
    }

    public function bind(User $actor, string $workspace, string $sourceId, ?string $version): void
    {
        DB::transaction(function () use ($actor, $workspace, $sourceId, $version): void {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $this->authorize($actor, $workspace);
            $source = DB::table('sources')->where('workspace_id', $workspace)->where('id', $sourceId)->lockForUpdate()->first();
            abort_unless($source, 404);
            abort_unless(in_array($source->transport, array_merge(['webhook'], InboundMessage::CHANNELS), true), 422, 'This source does not support custom adapters.');
            $binding = DB::table('source_adapter_bindings')->where('workspace_id', $workspace)->where('source_id', $source->id);
            if ($version === null) {
                $binding->delete();
            } else {
                $revision = DB::table('adapter_versions')->where('workspace_id', $workspace)->where('id', $version)->first();
                abort_unless($revision, 404);
                if ($binding->exists()) {
                    $binding->update(['adapter_version_id' => $revision->id]);
                } else {
                    DB::table('source_adapter_bindings')->insert(['workspace_id' => $workspace, 'source_id' => $source->id, 'adapter_version_id' => $revision->id]);
                }
            }
            $this->audit->record($workspace, $actor->id, 'source.adapter_bound', ['source_id' => $source->id, 'version_id' => $version]);
        }, 3);
    }

    public function normalize(string $workspace, string $source, string $transport, string $raw): array
    {
        if (in_array($transport, array_merge(['webhook'], InboundMessage::CHANNELS), true)) {
            $version = DB::table('source_adapter_bindings as b')->join('adapter_versions as v', function ($join): void {
                $join->on('v.workspace_id', '=', 'b.workspace_id')->on('v.id', '=', 'b.adapter_version_id');
            })->where('b.workspace_id', $workspace)->where('b.source_id', $source)->select('v.id', 'v.definition')->first();
            if ($version) {
                return [Mapping::apply($version->definition, $raw), $version->id];
            }
        }

        if (in_array($transport, InboundMessage::CHANNELS, true)) {
            return [InboundMessage::decode($transport, $raw), $transport.':1.0'];
        }

        return [CanonicalEvent::decode($raw), 'native:1.0'];
    }

    public function authorize(User $actor, string $workspace): void
    {
        abort_unless($this->access->allows($actor, $workspace, MembershipRole::Owner, MembershipRole::Admin), 403);
    }
}
