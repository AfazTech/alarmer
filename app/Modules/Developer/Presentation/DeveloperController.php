<?php

namespace App\Modules\Developer\Presentation;

use App\Modules\Alerts\Application\AlertActions;
use App\Modules\Alerts\Application\ResolveAlert;
use App\Modules\Identity\Application\ApiKeys;
use App\Modules\Ingestion\Application\ManualEvents;
use App\Modules\Ingestion\Application\Sources;
use App\Modules\Rules\Application\Rules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class DeveloperController
{
    // Explicit allowlists: never expose token hashes, encrypted configuration,
    // message bodies, raw payloads or credentials through inventory endpoints.
    private const INVENTORY = [
        'sources' => ['sources:read', 'sources', ['id', 'name', 'transport', 'enabled', 'created_at', 'updated_at']],
        'events' => ['events:read', 'ingress_events', ['id', 'source_id', 'external_event_id', 'state', 'adapter_revision', 'received_at', 'normalized_at', 'content_pruned_at']],
        'rules' => ['rules:read', 'rules', ['id', 'name', 'source_id', 'enabled', 'active_revision', 'created_at', 'updated_at']],
        'destinations' => ['configuration:read', 'destinations', ['id', 'name', 'channel', 'enabled', 'provider_instance_id', 'interval_seconds', 'verified_at']],
        'providers' => ['configuration:read', 'provider_instances', ['id', 'name', 'channel', 'enabled', 'revision', 'interval_seconds', 'managed_key', 'managed_version']],
        'schedules' => ['configuration:read', 'schedules', ['id', 'source_id', 'name', 'kind', 'timezone', 'enabled', 'next_at', 'missed_policy', 'definition']],
        'contacts' => ['configuration:read', 'contacts', ['id', 'name', 'require_verified', 'destination_ids']],
        'groups' => ['configuration:read', 'contact_groups', ['id', 'name', 'contact_ids']],
        'rotations' => ['configuration:read', 'on_call_rotations', ['id', 'name', 'starts_at', 'shift_seconds', 'timezone', 'contact_ids']],
        'adapters' => ['configuration:read', 'adapters', ['id', 'name', 'created_at', 'updated_at']],
        'maintenance' => ['configuration:read', 'maintenance_windows', ['id', 'name', 'starts_at', 'ends_at', 'enabled']],
        'overrides' => ['configuration:read', 'on_call_overrides', ['id', 'rotation_id', 'contact_id', 'starts_at', 'ends_at']],
        'deliveries' => ['alerts:read', 'deliveries', ['id', 'alert_id', 'destination_id', 'phase', 'state', 'attempt_count', 'due_at', 'created_at', 'updated_at']],
        'attempts' => ['alerts:read', 'delivery_attempts', ['id', 'delivery_id', 'number', 'state', 'error_code', 'provider_instance_id', 'provider_revision', 'started_at', 'finished_at', 'receipt_state', 'receipt_at']],
        'api-keys' => ['keys:manage', 'api_keys', ['id', 'name', 'user_id', 'scopes', 'expires_at', 'revoked_at', 'created_at']],
        'templates' => ['configuration:read', 'templates', ['id', 'name', 'created_at', 'updated_at']],
    ];

    public function __construct(private ApiKeys $keys) {}

    public function index(Request $request, string $workspace, string $resource): JsonResponse
    {
        abort_unless(isset(self::INVENTORY[$resource]), 404);
        [$scope, $table, $columns] = self::INVENTORY[$resource];
        $this->keys->authorize($request->bearerToken(), $workspace, $scope);
        $data = $request->validate(['per_page' => 'sometimes|integer|min:1|max:100', 'page' => 'sometimes|integer|min:1']);

        return $this->response(DB::table($table)->where('workspace_id', $workspace)->select($columns)->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 25))->withQueryString()->toArray());
    }

    public function show(Request $request, string $workspace, string $resource, string $id): JsonResponse
    {
        abort_unless(isset(self::INVENTORY[$resource]), 404);
        [$scope, $table, $columns] = self::INVENTORY[$resource];
        $this->keys->authorize($request->bearerToken(), $workspace, $scope);
        $row = DB::table($table)->where('workspace_id', $workspace)->where('id', $id)->first($columns);
        abort_unless($row, 404);

        return $this->response(['data' => $row]);
    }

    public function createSource(Request $request, string $workspace): JsonResponse
    {
        $this->keys->authorize($request->bearerToken(), $workspace, 'sources:write');

        return DB::transaction(function () use ($request, $workspace): JsonResponse {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $actor = $this->keys->authorize($request->bearerToken(), $workspace, 'sources:write');
            $data = $request->validate(['name' => 'required|string|max:100', 'transport' => 'required|in:native,webhook,manual,email,telegram,bale,sms']);
            $source = app(Sources::class)->create($actor, $workspace, $data['name'], $data['transport']);

            return $this->response(['data' => $source], 201);
        }, 3);
    }

    public function manual(Request $request, string $workspace, string $source): JsonResponse
    {
        $this->keys->authorize($request->bearerToken(), $workspace, 'events:write');

        return DB::transaction(function () use ($request, $workspace, $source): JsonResponse {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $actor = $this->keys->authorize($request->bearerToken(), $workspace, 'events:write');
            $result = app(ManualEvents::class)->submit($actor, $workspace, $source, $request->only(['event_id', 'external_alert_id', 'type', 'title', 'message', 'severity', 'status', 'occurred_at', 'resource']));

            return $this->response(['data' => $result], $result['duplicate'] ? 200 : 202);
        }, 3);
    }

    public function publishRule(Request $request, string $workspace): JsonResponse
    {
        $this->keys->authorize($request->bearerToken(), $workspace, 'rules:write');

        return DB::transaction(function () use ($request, $workspace): JsonResponse {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $actor = $this->keys->authorize($request->bearerToken(), $workspace, 'rules:write');
            $data = $request->validate(['name' => 'required|string|max:100', 'definition' => 'required|array', 'rule_id' => 'nullable|string|size:26']);
            $id = app(Rules::class)->publish($actor, $workspace, $data['name'], JsonFields::object($request, 'definition'), $data['rule_id'] ?? null);
            $row = DB::table('rules')->where('workspace_id', $workspace)->where('id', $id)->first(['id', 'name', 'active_revision', 'enabled']);

            return $this->response(['data' => $row], 201);
        }, 3);
    }

    public function ruleVersions(Request $request, string $workspace, string $rule): JsonResponse
    {
        $this->keys->authorize($request->bearerToken(), $workspace, 'rules:read');
        abort_unless(DB::table('rules')->where('workspace_id', $workspace)->where('id', $rule)->exists(), 404);
        $data = $request->validate(['per_page' => 'sometimes|integer|min:1|max:100', 'page' => 'sometimes|integer|min:1']);
        $versions = DB::table('rule_versions')->where('workspace_id', $workspace)->where('rule_id', $rule)->select('id', 'revision', 'definition', 'created_at')->orderByDesc('revision')->paginate((int) ($data['per_page'] ?? 25))->withQueryString();
        $versions->through(function ($row) {
            $row->definition = json_decode($row->definition, true, flags: JSON_THROW_ON_ERROR);

            return $row;
        });

        return $this->response($versions->toArray());
    }

    public function action(Request $request, string $workspace, string $alert, string $action): JsonResponse
    {
        $this->keys->authorize($request->bearerToken(), $workspace, 'alerts:write');

        return DB::transaction(function () use ($request, $workspace, $alert, $action): JsonResponse {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $actor = $this->keys->authorize($request->bearerToken(), $workspace, 'alerts:write');
            if ($action === 'resolve') {
                app(ResolveAlert::class)->execute($actor, $workspace, $alert);
            } else {
                $data = $request->validate(['minutes' => ($action === 'silence' ? 'required' : 'nullable').'|integer|min:1|max:10080']);
                app(AlertActions::class)->apply($actor, $workspace, $alert, $action, isset($data['minutes']) ? (int) $data['minutes'] : null);
            }
            $row = DB::table('alerts')->where('workspace_id', $workspace)->where('id', $alert)->first(['id', 'state', 'acknowledged_at', 'silenced_until', 'resolved_at']);

            return $this->response(['data' => $row]);
        }, 3);
    }

    private function response(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'no-store');
    }
}
