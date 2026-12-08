<?php

namespace App\Modules\Rules\Application;

use App\Contracts\WorkspaceAuthorization;
use App\Models\User;
use App\Modules\Contacts\Application\Directory;
use App\Modules\Identity\Application\Audit;
use App\Modules\Identity\Domain\MembershipRole;
use App\Modules\Rules\Domain\Conditions;
use App\Modules\Rules\Domain\LinearPolicy;
use App\Modules\Templates\Application\Templates;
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
            'd' => 'required|array:schema_version,sources,match,identity,entry,nodes,resolve,retry,actions,storm,priority,grouping',
            'd.schema_version' => 'required|in:1.0',
            'd.sources' => 'required|array|size:1',
            'd.sources.0' => 'required|string|size:26',
            'd.match' => 'required|array',
            'd.identity' => 'required|array|min:1|max:5',
            'd.identity.*' => 'required|string|distinct',
            'd.entry' => 'required|string|max:48',
            'd.nodes' => 'required|array|min:2|max:24',
            'd.actions' => 'sometimes|array',
            'd.resolve' => 'required|array:automatic_recovery,manual,conditional,expires_after_seconds,recovery_destinations,recovery_respect_silence,recovery_template,recovery_template_version_id',
            'd.resolve.recovery_destinations' => 'sometimes|array|min:1|max:10',
            'd.resolve.recovery_destinations.*' => 'required|string|size:26|distinct',
            'd.resolve.recovery_respect_silence' => 'sometimes|boolean',
            'd.resolve.recovery_template' => 'sometimes|array',
            'd.resolve.recovery_template_version_id' => 'sometimes|string|size:26',
            'd.resolve.conditional' => 'nullable|array',
            'd.resolve.expires_after_seconds' => 'nullable|integer|min:1|max:604800',
            'd.grouping' => 'sometimes|array:paths,window_seconds',
            'd.grouping.paths' => 'required_with:d.grouping|array|min:1|max:5',
            'd.grouping.paths.*' => 'required|string|max:128|distinct|regex:/^labels\\.[A-Za-z0-9_-]+$/D',
            'd.grouping.window_seconds' => 'required_with:d.grouping|integer|min:10|max:3600',
            'd.priority' => 'sometimes|integer|min:0|max:100',
            'd.storm' => 'sometimes|array:max_alerts,window_seconds',
            'd.storm.max_alerts' => 'required_with:d.storm|integer|min:1|max:10000',
            'd.storm.window_seconds' => 'required_with:d.storm|integer|min:10|max:86400',
            'd.resolve.automatic_recovery' => 'required|boolean',
            'd.resolve.manual' => 'required|boolean',
            'd.retry' => 'required|array:max_attempts,backoff_seconds',
            'd.retry.max_attempts' => 'required|integer|min:1|max:5',
            'd.retry.backoff_seconds' => 'required|integer|min:10|max:600',
        ])->validate();
        foreach (['sources', 'identity', 'nodes'] as $list) {
            abort_unless(array_is_list($definition[$list]), 422, 'Expected a JSON list.');
        }
        $steps = LinearPolicy::compile($definition);
        foreach ($steps as $step) {
            Templates::snapshot($workspace, $step);
        }
        $definition['actions'] = LinearPolicy::actions($definition);
        $destinations = array_values(array_unique(array_filter(array_merge(array_column($steps, 'destination'), array_column($steps, 'fallback')))));
        $resolve = $definition['resolve'];
        if (isset($resolve['recovery_destinations'])) {
            abort_unless(array_is_list($resolve['recovery_destinations']), 422, 'Recovery destinations must be a list.');
            $destinations = array_values(array_unique(array_merge($destinations, $resolve['recovery_destinations'])));
        }
        if (isset($resolve['recovery_template']) || isset($resolve['recovery_template_version_id'])) {
            abort_unless(isset($resolve['recovery_destinations']) && ! isset($resolve['recovery_template'], $resolve['recovery_template_version_id']), 422, 'Choose recovery destinations and one template source.');
            Templates::snapshot($workspace, ['template' => $resolve['recovery_template'] ?? null, 'template_version_id' => $resolve['recovery_template_version_id'] ?? null]);
        }
        if (isset($resolve['recovery_respect_silence'])) {
            $definition['resolve']['recovery_respect_silence'] = (bool) $resolve['recovery_respect_silence'];
        }
        Conditions::validate($definition['match']);
        foreach ($definition['identity'] as $path) {
            if (! Conditions::validPath($path) || in_array($path, ['event_id', 'status', 'severity', 'title', 'message'], true)) {
                throw ValidationException::withMessages(['definition' => 'Identity must use stable fields.']);
            }
        }
        $definition['resolve']['automatic_recovery'] = (bool) $definition['resolve']['automatic_recovery'];
        $definition['resolve']['manual'] = (bool) $definition['resolve']['manual'];
        if (isset($definition['resolve']['conditional'])) {
            Conditions::validate($definition['resolve']['conditional']);
        }
        if (isset($definition['resolve']['expires_after_seconds'])) {
            $definition['resolve']['expires_after_seconds'] = (int) $definition['resolve']['expires_after_seconds'];
        }
        if (isset($definition['grouping'])) {
            abort_unless(isset($definition['grouping']['paths'], $definition['grouping']['window_seconds']) && array_is_list($definition['grouping']['paths']), 422, 'Group paths must be a list.');
            $definition['grouping']['window_seconds'] = (int) $definition['grouping']['window_seconds'];
        }
        $definition['priority'] = (int) ($definition['priority'] ?? 0);
        if (isset($definition['storm'])) {
            $definition['storm'] = array_map(fn ($value) => (int) $value, $definition['storm']);
        }
        $definition['retry'] = array_map(fn ($value) => (int) $value, $definition['retry']);
        $source = $definition['sources'][0];
        $identity = json_encode($definition['identity'], JSON_THROW_ON_ERROR);

        return DB::transaction(function () use ($actor, $workspace, $name, $definition, $ruleId, $source, $identity, $destinations): string {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $this->authorize($actor, $workspace);
            abort_unless(DB::table('sources')->where('workspace_id', $workspace)->where('id', $source)->exists(), 422, 'Invalid source.');
            foreach (LinearPolicy::compile($definition) as $step) {
                if ($recipient = $step['recipient']) {
                    abort_unless(DB::table(Directory::TABLES[$recipient['kind']])->where('workspace_id', $workspace)->where('id', $recipient['id'])->exists(), 422, 'Invalid recipient.');
                }
            }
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
