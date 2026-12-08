<?php

namespace App\Modules\Developer\Presentation;

use App\Contracts\WorkspaceAuthorization;
use App\Models\User;
use App\Modules\Adapters\Application\Adapters;
use App\Modules\Adapters\Domain\Mapping;
use App\Modules\Alerts\Application\Maintenance;
use App\Modules\Contacts\Application\Directory;
use App\Modules\Delivery\Application\DestinationProbes;
use App\Modules\Delivery\Application\Destinations;
use App\Modules\Delivery\Application\ManagedProfiles;
use App\Modules\Delivery\Application\ProviderInstances;
use App\Modules\Delivery\Application\Receipts;
use App\Modules\Identity\Application\ApiKeys;
use App\Modules\Identity\Application\Members;
use App\Modules\Identity\Domain\MembershipRole;
use App\Modules\Ingestion\Application\Sources;
use App\Modules\Reporting\Application\Retention;
use App\Modules\Rules\Application\Rules;
use App\Modules\Scheduling\Application\Schedules;
use App\Modules\Templates\Application\Templates;
use App\Modules\Templates\Domain\Renderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ManagementController
{
    public function __construct(private ApiKeys $keys) {}

    /** Explicit operations; never dispatch user strings as classes/methods. */
    public function create(Request $request, string $workspace, string $resource): JsonResponse
    {
        $scope = match ($resource) {
            'api-keys' => 'keys:manage', 'members' => 'members:manage', 'retention' => 'retention:write',
            default => 'configuration:write',
        };

        return $this->mutate($request, $workspace, $scope, function (User $actor) use ($request, $workspace, $resource): array {
            $input = $request->all();
            $id = match ($resource) {
                'adapters' => $this->adapter($actor, $workspace, $request),
                'templates' => $this->template($actor, $workspace, $request),
                'destinations' => app(Destinations::class)->create($actor, $workspace, $request->only(['name', 'channel', 'target', 'token', 'endpoint', 'interval_seconds', 'provider_instance_id'])),
                'providers' => app(ProviderInstances::class)->create($actor, $workspace, $request->only(['name', 'channel', 'token', 'endpoint', 'interval_seconds', 'managed_key'])),
                'schedules' => app(Schedules::class)->create($actor, $workspace, $request->only(['name', 'kind', 'timezone', 'missed_policy', 'title', 'message', 'severity', 'cron', 'interval_seconds', 'once_at'])),
                'contacts', 'groups', 'rotations' => app(Directory::class)->save($actor, $workspace, $this->kind($resource), $request->only(['name', 'members', 'starts_at', 'shift_seconds', 'timezone', 'require_verified'])),
                'maintenance' => app(Maintenance::class)->create($actor, $workspace, $input),
                'api-keys' => null,
                'members' => null,
                'retention' => null,
                default => abort(404),
            };
            if ($resource === 'api-keys') {
                $data = $request->validate(['name' => 'required|string|max:100', 'days' => 'required|integer|min:1|max:365'] + ApiKeys::scopeRules());
                $parent = DB::table('api_keys')->where('workspace_id', $workspace)->where('token_hash', hash('sha256', (string) $request->bearerToken()))->first();
                abort_unless($parent && array_is_list($data['scopes']) && ! array_diff($data['scopes'], json_decode($parent->scopes, true, flags: JSON_THROW_ON_ERROR)) && now()->addDays((int) $data['days'])->lte(Carbon::parse($parent->expires_at)), 403, 'Delegated keys cannot exceed parent scopes or lifetime.');
                $token = $this->keys->issue($actor, $workspace, $data['name'], (int) $data['days'], $data['scopes']);
                $id = DB::table('api_keys')->where('workspace_id', $workspace)->where('token_hash', hash('sha256', $token))->value('id');

                return ['id' => $id, 'token' => $token];
            }
            if ($resource === 'members') {
                $data = $request->validate(['email' => 'required|email|max:254', 'role' => 'required|in:admin,operator,viewer']);
                app(Members::class)->assign($actor, $workspace, $data['email'], MembershipRole::from($data['role']));

                return ['saved' => true];
            }
            if ($resource === 'retention') {
                $data = $request->validate(['raw_days' => 'present|nullable|integer|min:1|max:3650', 'confirm' => 'required|accepted']);
                app(Retention::class)->configure($actor, $workspace, $data['raw_days'] === null ? null : (int) $data['raw_days']);

                return ['raw_days' => $data['raw_days'] === null ? null : (int) $data['raw_days']];
            }

            return ['id' => $id];
        }, in_array($resource, ['members', 'retention'], true) ? 200 : 201);
    }

    public function change(Request $request, string $workspace, string $resource, string $id, string $operation): JsonResponse
    {
        $action = $resource.'/'.$operation;
        $scope = match ($action) {
            'sources/rotate', 'sources/enabled', 'sources/adapter' => 'sources:write',
            'rules/enabled', 'rules/rollback' => 'rules:write',
            'destinations/probe', 'destinations/verify' => 'simulator:live',
            'api-keys/revoke' => 'keys:manage',
            'members/remove' => 'members:manage',
            'schedules/enabled', 'destinations/enabled', 'providers/enabled', 'maintenance/enabled',
            'providers/rotate', 'providers/configure', 'providers/receipt-token', 'destinations/assign-provider',
            'contacts/update', 'groups/update', 'rotations/update', 'rotations/overrides' => 'configuration:write',
            default => abort(404),
        };

        return $this->mutate($request, $workspace, $scope, function (User $actor) use ($request, $workspace, $resource, $id, $operation, $action): array {
            if ($operation === 'enabled') {
                $data = $request->validate(['enabled' => 'required|boolean']);
                $table = ['sources' => 'sources', 'rules' => 'rules', 'schedules' => 'schedules', 'destinations' => 'destinations', 'providers' => 'provider_instances', 'maintenance' => 'maintenance_windows'][$resource];
                $row = DB::table($table)->where('workspace_id', $workspace)->where('id', $id)->first(['id', 'enabled']);
                abort_unless($row, 404);
                if ((bool) $row->enabled !== (bool) $data['enabled']) {
                    match ($resource) {
                        'sources' => app(Sources::class)->toggle($actor, $workspace, $id),
                        'rules' => app(Rules::class)->toggle($actor, $workspace, $id),
                        'schedules' => app(Schedules::class)->toggle($actor, $workspace, $id),
                        'destinations' => app(Destinations::class)->toggle($actor, $workspace, $id),
                        'providers' => app(ProviderInstances::class)->toggle($actor, $workspace, $id),
                        'maintenance' => app(Maintenance::class)->toggle($actor, $workspace, $id),
                    };
                }

                return ['id' => $row->id, 'enabled' => (bool) $data['enabled']];
            }
            switch ($action) {
                case 'sources/rotate':
                    return app(Sources::class)->rotate($actor, $workspace, $id);
                case 'sources/adapter':
                    $data = $request->validate(['version' => 'present|nullable|string|size:26']);
                    app(Adapters::class)->bind($actor, $workspace, $id, $data['version']);
                    break;
                case 'rules/rollback':
                    $data = $request->validate(['revision' => 'required|integer|min:1']);
                    $rule = DB::table('rules')->where('workspace_id', $workspace)->where('id', $id)->first();
                    abort_unless($rule, 404);
                    $version = DB::table('rule_versions')->where('workspace_id', $workspace)->where('rule_id', $rule->id)->where('revision', $data['revision'])->first();
                    abort_unless($version, 404);
                    app(Rules::class)->publish($actor, $workspace, $rule->name, $version->definition, $rule->id);

                    return ['id' => $rule->id, 'active_revision' => (int) $rule->active_revision + 1];
                case 'providers/rotate':
                    app(ProviderInstances::class)->rotate($actor, $workspace, $id, $request->only(['token', 'endpoint']));
                    break;
                case 'providers/configure':
                    app(ProviderInstances::class)->configure($actor, $workspace, $id, $request->only(['name', 'interval_seconds']));
                    break;
                case 'providers/receipt-token':
                    return ['id' => $id, 'token' => app(Receipts::class)->rotate($actor, $workspace, $id)];
                case 'destinations/assign-provider':
                    $data = $request->validate(['provider_instance_id' => 'required|string|size:26']);
                    app(Destinations::class)->assign($actor, $workspace, $id, $data['provider_instance_id']);
                    break;
                case 'destinations/probe':
                    $request->validate(['confirm_send' => 'required|accepted']);

                    return ['id' => app(DestinationProbes::class)->issue($actor, $workspace, $id), 'state' => 'queued'];
                case 'destinations/verify':
                    $data = $request->validate(['verification_code' => 'required|string|regex:/^[0-9]{8}$/D']);

                    // A failed check must commit its attempt counter; throw outside the transaction.
                    return ['id' => $id, 'verified' => app(DestinationProbes::class)->confirm($actor, $workspace, $id, $data['verification_code'])];
                case 'contacts/update':
                case 'groups/update':
                case 'rotations/update':
                    app(Directory::class)->save($actor, $workspace, $this->kind($resource), $request->only(['name', 'members', 'starts_at', 'shift_seconds', 'timezone', 'require_verified']), $id);
                    break;
                case 'rotations/overrides':
                    return ['id' => app(Directory::class)->override($actor, $workspace, $id, $request->only(['contact_id', 'starts_at', 'ends_at']))];
                case 'api-keys/revoke':
                    $this->keys->revoke($actor, $workspace, $id);
                    break;
                case 'members/remove':
                    abort_unless(ctype_digit($id) && (int) $id > 0, 422);
                    app(Members::class)->remove($actor, $workspace, (int) $id);
                    break;
            }

            return ['id' => $id];
        }, $action === 'destinations/probe' ? 202 : ($action === 'rotations/overrides' ? 201 : 200));
    }

    public function versions(Request $request, string $workspace, string $resource, string $id): JsonResponse
    {
        $this->keys->authorize($request->bearerToken(), $workspace, 'configuration:read');
        [$table, $family] = $resource === 'adapters' ? ['adapter_versions', 'adapter_id'] : ['template_versions', 'template_id'];
        abort_unless(DB::table($resource)->where('workspace_id', $workspace)->where('id', $id)->exists(), 404);
        $data = $request->validate(['per_page' => 'sometimes|integer|min:1|max:100', 'page' => 'sometimes|integer|min:1']);
        $page = DB::table($table)->where('workspace_id', $workspace)->where($family, $id)->select('id', 'revision', 'definition', 'created_at')->orderByDesc('revision')->paginate((int) ($data['per_page'] ?? 25))->withQueryString();
        $page->through(function ($row) {
            $row->definition = json_decode($row->definition, false, flags: JSON_THROW_ON_ERROR);

            return $row;
        });

        return $this->response($page->toArray());
    }

    public function preview(Request $request, string $workspace, string $resource): JsonResponse
    {
        $this->keys->authorize($request->bearerToken(), $workspace, 'configuration:read');
        if ($resource === 'adapters') {
            $data = $request->validate(['definition' => 'required|array', 'payload' => 'required|string|max:65536']);

            return $this->response(['data' => Mapping::apply(JsonFields::object($request, 'definition'), $data['payload'])]);
        }
        $data = $request->validate(['definition' => 'required|array', 'context' => 'present|array', 'channel' => 'required|in:telegram,email,webhook,bale,sms,call,push']);

        return $this->response(['data' => Renderer::render(json_decode(JsonFields::object($request, 'definition'), true, flags: JSON_THROW_ON_ERROR), $data['channel'], json_decode(JsonFields::object($request, 'context'), true, flags: JSON_THROW_ON_ERROR))]);
    }

    public function catalog(Request $request, string $workspace): JsonResponse
    {
        $this->keys->authorize($request->bearerToken(), $workspace, 'configuration:read');

        return $this->response(['data' => ManagedProfiles::catalog()]);
    }

    public function members(Request $request, string $workspace): JsonResponse
    {
        $actor = $this->keys->authorize($request->bearerToken(), $workspace, 'members:manage');
        abort_unless(app(WorkspaceAuthorization::class)->allows($actor, $workspace, MembershipRole::Owner), 403);
        $data = $request->validate(['per_page' => 'sometimes|integer|min:1|max:100', 'page' => 'sometimes|integer|min:1']);

        return $this->response(DB::table('memberships')->join('users', 'users.id', '=', 'memberships.user_id')->where('memberships.workspace_id', $workspace)->select('users.id', 'users.name', 'users.email', 'memberships.role')->orderBy('users.id')->paginate((int) ($data['per_page'] ?? 25))->withQueryString()->toArray());
    }

    private function adapter(User $actor, string $workspace, Request $request): string
    {
        $data = $request->validate(['name' => 'required|string|max:100', 'definition' => 'required|array', 'adapter_id' => 'nullable|string|size:26']);

        return app(Adapters::class)->publish($actor, $workspace, $data['name'], JsonFields::object($request, 'definition'), $data['adapter_id'] ?? null);
    }

    private function template(User $actor, string $workspace, Request $request): string
    {
        $data = $request->validate(['name' => 'required|string|max:100', 'definition' => 'required|array', 'template_id' => 'nullable|string|size:26']);

        return app(Templates::class)->publish($actor, $workspace, $data['name'], json_decode(JsonFields::object($request, 'definition'), true, flags: JSON_THROW_ON_ERROR), $data['template_id'] ?? null);
    }

    private function kind(string $resource): string
    {
        return ['contacts' => 'contact', 'groups' => 'group', 'rotations' => 'rotation'][$resource];
    }

    private function mutate(Request $request, string $workspace, string $scope, callable $operation, int $status): JsonResponse
    {
        $this->keys->authorize($request->bearerToken(), $workspace, $scope);
        $result = DB::transaction(function () use ($request, $workspace, $scope, $operation): array {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $actor = $this->keys->authorize($request->bearerToken(), $workspace, $scope);

            return $operation($actor);
        }, 3);
        if (array_key_exists('verified', $result) && $result['verified'] === false) {
            throw ValidationException::withMessages(['verification_code' => 'Incorrect verification code.']);
        }

        return $this->response(['data' => $result], $status);
    }

    private function response(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'no-store');
    }
}
