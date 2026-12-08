<?php

namespace App\Modules\Alerts\Presentation;

use App\Contracts\WorkspaceAuthorization;
use App\Modules\Alerts\Application\AlertActions;
use App\Modules\Alerts\Application\EvaluateEvent;
use App\Modules\Delivery\Application\Destinations;
use App\Modules\Identity\Application\ApiKeys;
use App\Modules\Identity\Domain\MembershipRole;
use App\Modules\Rules\Application\Rules;
use App\Modules\Rules\Domain\LinearPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class AlertController
{
    public function __construct(private WorkspaceAuthorization $access, private ApiKeys $keys, private Rules $rules, private Destinations $destinations, private EvaluateEvent $engine, private AlertActions $actions) {}

    public function index(Request $request, string $workspace): Response
    {
        $role = $this->access->role($request->user(), $workspace);
        abort_unless($role, 403);
        $manage = in_array($role, [MembershipRole::Owner, MembershipRole::Admin], true);
        $operate = $manage || $role === MembershipRole::Operator;
        $state = $request->validate(['state' => 'nullable|in:active,resolved,expired'])['state'] ?? null;
        $alerts = $this->alerts($workspace, $state)->paginate(25, pageName: 'alerts')->withQueryString();
        $rules = $manage ? DB::table('rules as r')->join('rule_versions as v', function ($join): void {
            $join->on('r.workspace_id', '=', 'v.workspace_id')->on('r.id', '=', 'v.rule_id')->on('r.active_revision', '=', 'v.revision');
        })->where('r.workspace_id', $workspace)->select('r.id', 'r.name', 'r.enabled', 'r.active_revision', 'v.definition')->orderBy('r.name')->orderBy('r.id')->paginate(25, pageName: 'rules')->withQueryString() : null;
        $destinations = $manage ? DB::table('destinations')->where('workspace_id', $workspace)->select('id', 'name', 'channel', 'enabled', 'interval_seconds', 'provider_instance_id')->orderBy('name')->orderBy('id')->paginate(25, pageName: 'destinations')->withQueryString() : null;
        $sources = $manage ? DB::table('sources')->where('workspace_id', $workspace)->select('id', 'name')->orderBy('name')->limit(100)->get() : [];

        $providers = $manage ? DB::table('provider_instances')->where('workspace_id', $workspace)->where('enabled', true)->select('id', 'name', 'channel')->orderBy('name')->limit(100)->get() : [];

        return Inertia::render('Alerts', compact('workspace', 'manage', 'operate', 'alerts', 'rules', 'destinations', 'sources', 'state', 'providers'));
    }

    public function show(Request $request, string $workspace, string $alert): Response
    {
        $role = $this->access->role($request->user(), $workspace);
        abort_unless($role, 403);
        $operate = $role !== MembershipRole::Viewer;
        $data = $this->detail($workspace, $alert);
        $permissions = $data['actions'];
        $data['canAcknowledge'] = in_array($role->value, $permissions['acknowledge'], true);
        $data['canSilence'] = in_array($role->value, $permissions['silence'], true);

        return Inertia::render('AlertDetail', ['workspace' => $workspace, 'operate' => $operate] + $data);
    }

    public function apiIndex(Request $request, string $workspace): JsonResponse
    {
        $this->keys->authorize($request->bearerToken(), $workspace, 'alerts:read');
        $state = $request->validate(['state' => 'nullable|in:active,resolved,expired'])['state'] ?? null;

        return response()->json($this->alerts($workspace, $state)->paginate(25))->header('Cache-Control', 'no-store');
    }

    public function apiShow(Request $request, string $workspace, string $alert): JsonResponse
    {
        $this->keys->authorize($request->bearerToken(), $workspace, 'alerts:read');

        return response()->json(['data' => $this->detail($workspace, $alert)])->header('Cache-Control', 'no-store');
    }

    public function resolve(Request $request, string $workspace, string $alert): RedirectResponse
    {
        DB::transaction(function () use ($request, $workspace, $alert): void {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            abort_unless($this->access->allows($request->user(), $workspace, MembershipRole::Owner, MembershipRole::Admin, MembershipRole::Operator), 403);
            $row = DB::table('alerts')->where('workspace_id', $workspace)->where('id', $alert)->lockForUpdate()->first();
            abort_unless($row, 404);
            $version = DB::table('rule_versions')->where('workspace_id', $workspace)->where('id', $row->rule_version_id)->first();
            abort_unless(json_decode($version->definition, true, flags: JSON_THROW_ON_ERROR)['resolve']['manual'], 403);
            if ($row->state === 'active') {
                $this->engine->close($workspace, $row->id, null, $request->user()->id);
                DB::table('alert_identities')->where('workspace_id', $workspace)->where('rule_id', $row->rule_id)->where('identity_key', $row->identity_key)->where('active_alert_id', $row->id)->update(['active_alert_id' => null, 'watermark' => max($row->last_occurred_at, now()->utc()->format('Y-m-d\TH:i:s.u\Z'))]);
            }
        }, 3);

        return redirect()->route('alerts.show', [$workspace, $alert]);
    }

    public function action(Request $request, string $workspace, string $alert, string $action): RedirectResponse
    {
        $data = $request->validate(['minutes' => ($action === 'silence' ? 'required' : 'nullable').'|integer|min:1|max:10080']);
        $this->actions->apply($request->user(), $workspace, $alert, $action, isset($data['minutes']) ? (int) $data['minutes'] : null);

        return redirect()->route('alerts.show', [$workspace, $alert]);
    }

    public function publish(Request $request, string $workspace): RedirectResponse
    {
        $this->rules->authorize($request->user(), $workspace);
        $data = $request->validate(['name' => 'required|string|max:100', 'definition' => 'required|string|max:65536', 'rule_id' => 'nullable|string|size:26']);
        $this->rules->publish($request->user(), $workspace, $data['name'], $data['definition'], $data['rule_id'] ?? null);

        return redirect()->route('alerts.index', $workspace);
    }

    public function ruleHistory(Request $request, string $workspace, string $rule): Response
    {
        $this->rules->authorize($request->user(), $workspace);
        $record = DB::table('rules')->where('workspace_id', $workspace)->where('id', $rule)->first();
        abort_unless($record, 404);
        $versions = DB::table('rule_versions')->where('workspace_id', $workspace)->where('rule_id', $record->id)->orderByDesc('revision')->paginate(25);

        return Inertia::render('RuleHistory', ['workspace' => $workspace, 'rule' => $record, 'versions' => $versions]);
    }

    public function rollback(Request $request, string $workspace, string $rule): RedirectResponse
    {
        $data = $request->validate(['revision' => 'required|integer|min:1']);
        DB::transaction(function () use ($request, $workspace, $rule, $data): void {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $this->rules->authorize($request->user(), $workspace);
            $record = DB::table('rules')->where('workspace_id', $workspace)->where('id', $rule)->first();
            abort_unless($record, 404);
            $version = DB::table('rule_versions')->where('workspace_id', $workspace)->where('rule_id', $record->id)->where('revision', $data['revision'])->first();
            abort_unless($version, 404);
            // Revalidate against current workspace configuration and publish a new immutable revision.
            $this->rules->publish($request->user(), $workspace, $record->name, $version->definition, $record->id);
        }, 3);

        return redirect()->route('rules.history', [$workspace, $rule]);
    }

    public function toggleRule(Request $request, string $workspace, string $rule): RedirectResponse
    {
        $this->rules->toggle($request->user(), $workspace, $rule);

        return redirect()->route('alerts.index', $workspace);
    }

    public function destination(Request $request, string $workspace): RedirectResponse
    {
        $this->destinations->create($request->user(), $workspace, $request->only(['name', 'channel', 'target', 'token', 'endpoint', 'interval_seconds', 'provider_instance_id']));

        return redirect()->route('alerts.index', $workspace);
    }

    public function toggleDestination(Request $request, string $workspace, string $destination): RedirectResponse
    {
        $this->destinations->toggle($request->user(), $workspace, $destination);

        return redirect()->route('alerts.index', $workspace);
    }

    private function alerts(string $workspace, ?string $state)
    {
        return DB::table('alerts')->where('workspace_id', $workspace)->when($state, fn ($q) => $q->where('state', $state))->select('id', 'rule_id', 'rule_version_id', 'title', 'severity', 'state', 'occurrences', 'created_at', 'resolved_at', 'acknowledged_at', 'acknowledged_by', 'silenced_until', 'expires_at', 'expired_at', 'storm_suppressed', 'group_id')->orderByDesc('id');
    }

    private function detail(string $workspace, string $id): array
    {
        $alert = $this->alerts($workspace, null)->where('id', $id)->first();
        abort_unless($alert, 404);
        $version = DB::table('rule_versions')->where('workspace_id', $workspace)->where('id', $alert->rule_version_id)->first();
        $definition = json_decode($version->definition, true, flags: JSON_THROW_ON_ERROR);
        $manual = $definition['resolve']['manual'];
        $actions = LinearPolicy::actions($definition);
        $timeline = DB::table('alert_timeline')->where('workspace_id', $workspace)->where('alert_id', $alert->id)->select('id', 'action', 'event_id', 'details', 'created_at')->orderByDesc('id')->paginate(25, pageName: 'timeline')->withQueryString();
        $deliveries = DB::table('deliveries as d')->join('destinations as t', function ($join): void {
            $join->on('d.workspace_id', '=', 't.workspace_id')->on('d.destination_id', '=', 't.id');
        })->where('d.workspace_id', $workspace)->where('d.alert_id', $alert->id)->select('d.id', 't.name', 't.channel', 'd.state', 'd.attempt_count', 'd.max_attempts', 'd.due_at', 'd.step_key', 'd.phase', 'd.stop_on_ack', 'd.respect_silence')->orderBy('d.id')->get();
        $attempts = DB::table('delivery_attempts as a')->join('deliveries as d', function ($join): void {
            $join->on('a.workspace_id', '=', 'd.workspace_id')->on('a.delivery_id', '=', 'd.id');
        })->where('d.workspace_id', $workspace)->where('d.alert_id', $alert->id)->select('a.id', 'a.delivery_id', 'a.number', 'a.state', 'a.error_code', 'a.provider_id', 'a.provider_instance_id', 'a.provider_revision', 'a.receipt_state', 'a.receipt_at', 'a.batch_key', 'a.started_at', 'a.finished_at')->orderByDesc('a.id')->paginate(25, pageName: 'attempts')->withQueryString();

        $group = $alert->group_id ? DB::table('alerts')->where('workspace_id', $workspace)->where('group_id', $alert->group_id)->select('id', 'title', 'state', 'severity')->orderBy('id')->paginate(25, pageName: 'group')->withQueryString() : null;

        return compact('alert', 'manual', 'actions', 'timeline', 'deliveries', 'attempts', 'group');
    }
}
