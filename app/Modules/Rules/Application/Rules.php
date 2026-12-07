<?php

namespace App\Modules\Rules\Application;

use App\Contracts\WorkspaceAuthorization;
use App\Models\User;
use App\Modules\Identity\Application\Audit;
use App\Modules\Identity\Domain\MembershipRole;
use App\Modules\Rules\Domain\Conditions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;

final class Rules
{
    public function __construct(private WorkspaceAuthorization $access, private Audit $audit) {}

    public function publish(User $actor, string $workspace, string $name, string $json, ?string $ruleId = null): string
    {
        $this->authorize($actor, $workspace);
        abort_if(strlen($json) > 65536, 413);
        try {
            $definition = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ValidationException::withMessages(['definition' => 'Invalid JSON.']);
        }
        validator(['name' => $name, 'd' => $definition], [
            'name' => 'required|string|max:100',
            'd' => 'required|array:schema_version,sources,match,identity,entry,nodes,resolve,retry',
            'd.schema_version' => 'required|in:1.0',
            'd.sources' => 'required|array|size:1',
            'd.sources.0' => 'required|string|size:26',
            'd.match' => 'required|array',
            'd.identity' => 'required|array|min:1|max:5',
            'd.identity.*' => 'required|string|distinct',
            'd.entry' => 'required|in:notify',
            'd.nodes' => 'required|array|size:2',
            'd.nodes.0' => 'required|array:id,kind,destinations,next',
            'd.nodes.0.id' => 'required|in:notify',
            'd.nodes.0.kind' => 'required|in:notification',
            'd.nodes.0.destinations' => 'required|array|min:1|max:10',
            'd.nodes.0.destinations.*' => 'required|string|size:26|distinct',
            'd.nodes.0.next' => 'required|in:end',
            'd.nodes.1' => 'required|array:id,kind',
            'd.nodes.1.id' => 'required|in:end',
            'd.nodes.1.kind' => 'required|in:finish',
            'd.resolve' => 'required|array:automatic_recovery,manual',
            'd.resolve.automatic_recovery' => 'required|boolean',
            'd.resolve.manual' => 'required|boolean',
            'd.retry' => 'required|array:max_attempts,backoff_seconds',
            'd.retry.max_attempts' => 'required|integer|min:1|max:5',
            'd.retry.backoff_seconds' => 'required|integer|min:10|max:600',
        ])->validate();
        foreach (['sources', 'identity', 'nodes'] as $list) {
            abort_unless(array_is_list($definition[$list]), 422, 'Expected a JSON list.');
        }
        abort_unless(array_is_list($definition['nodes'][0]['destinations']), 422, 'Expected a destination list.');
        Conditions::validate($definition['match']);
        foreach ($definition['identity'] as $path) {
            if (! Conditions::validPath($path) || in_array($path, ['event_id', 'status', 'severity', 'title', 'message'], true)) {
                throw ValidationException::withMessages(['definition' => 'Identity must use stable fields.']);
            }
        }
        $definition['resolve'] = array_map(fn ($value) => (bool) $value, $definition['resolve']);
        $definition['retry'] = array_map(fn ($value) => (int) $value, $definition['retry']);
        $source = $definition['sources'][0];
        $identity = json_encode($definition['identity'], JSON_THROW_ON_ERROR);

        return DB::transaction(function () use ($actor, $workspace, $name, $definition, $ruleId, $source, $identity): string {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $this->authorize($actor, $workspace);
            abort_unless(DB::table('sources')->where('workspace_id', $workspace)->where('id', $source)->exists(), 422, 'Invalid source.');
            $destinations = $definition['nodes'][0]['destinations'];
            abort_unless(DB::table('destinations')->where('workspace_id', $workspace)->whereIn('id', $destinations)->count() === count($destinations), 422, 'Invalid destination.');
            $revision = 1;
            if ($ruleId === null) {
                $ruleId = (string) Str::ulid();
                DB::table('rules')->insert(['id' => $ruleId, 'workspace_id' => $workspace, 'source_id' => $source, 'name' => $name, 'identity' => $identity, 'active_revision' => 1, 'created_at' => now(), 'updated_at' => now()]);
            } else {
                $rule = DB::table('rules')->where('workspace_id', $workspace)->where('id', $ruleId)->lockForUpdate()->first();
                abort_unless($rule, 404);
                $ruleId = $rule->id;
                abort_unless($rule->source_id === $source && json_decode($rule->identity, true) === $definition['identity'], 422, 'Source and identity are immutable for this rule family.');
                $revision = $rule->active_revision + 1;
                DB::table('rules')->where('workspace_id', $workspace)->where('id', $ruleId)->update(['active_revision' => $revision, 'name' => $name, 'updated_at' => now()]);
            }
            $id = (string) Str::ulid();
            DB::table('rule_versions')->insert(['id' => $id, 'workspace_id' => $workspace, 'rule_id' => $ruleId, 'revision' => $revision, 'definition' => json_encode($definition, JSON_THROW_ON_ERROR), 'created_at' => now()]);
            $this->audit->record($workspace, $actor->id, 'rule.published', ['rule_id' => $ruleId, 'version_id' => $id]);

            return $ruleId;
        }, 3);
    }

    public function toggle(User $actor, string $workspace, string $ruleId): void
    {
        DB::transaction(function () use ($actor, $workspace, $ruleId): void {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $this->authorize($actor, $workspace);
            $rule = DB::table('rules')->where('workspace_id', $workspace)->where('id', $ruleId)->lockForUpdate()->first();
            abort_unless($rule, 404);
            DB::table('rules')->where('workspace_id', $workspace)->where('id', $rule->id)->update(['enabled' => ! $rule->enabled, 'updated_at' => now()]);
            $this->audit->record($workspace, $actor->id, 'rule.toggled', ['rule_id' => $rule->id, 'enabled' => ! $rule->enabled]);
        }, 3);
    }

    public function authorize(User $actor, string $workspace): void
    {
        abort_unless($this->access->allows($actor, $workspace, MembershipRole::Owner, MembershipRole::Admin), 403);
    }
}
