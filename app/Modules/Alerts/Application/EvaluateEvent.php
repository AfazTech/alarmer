<?php

namespace App\Modules\Alerts\Application;

use App\Modules\Delivery\Application\DeliveryPlan;
use App\Modules\Rules\Domain\Conditions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class EvaluateEvent
{
    public function __construct(private Timeline $timeline, private DeliveryPlan $delivery) {}

    // Called inside ingress worker transaction. Workspace lock serializes rule publication,
    // correlation generation changes and delivery claims for the same workspace.
    public function execute(string $workspace, string $source, string $eventId, array $event): void
    {
        DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
        $rules = DB::table('rules')->where('workspace_id', $workspace)->where('source_id', $source)->orderBy('id')->get();
        foreach ($rules as $rule) {
            if (DB::table('rule_evaluations')->where('workspace_id', $workspace)->where('event_id', $eventId)->where('rule_id', $rule->id)->exists()) {
                continue;
            }
            $version = DB::table('rule_versions')->where('workspace_id', $workspace)->where('rule_id', $rule->id)->where('revision', $rule->active_revision)->first();
            $definition = json_decode($version->definition, true, flags: JSON_THROW_ON_ERROR);
            $values = [];
            foreach (json_decode($rule->identity, true, flags: JSON_THROW_ON_ERROR) as $path) {
                $values[] = Conditions::value($event, $path);
            }
            if (array_filter($values, fn ($v) => ! is_scalar($v) || $v === '') !== []) {
                $this->trace($workspace, $eventId, $rule->id, $version->id, 'missing_identity');

                continue;
            }
            $key = hash('sha256', json_encode($values, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
            $identity = DB::table('alert_identities')->where('workspace_id', $workspace)->where('rule_id', $rule->id)->where('identity_key', $key);
            $row = $identity->first();
            $active = $row?->active_alert_id ? DB::table('alerts')->where('workspace_id', $workspace)->where('id', $row->active_alert_id)->first() : null;
            if ($active && app(ExpireAlerts::class)->expire($workspace, $active->id)) {
                $active = null;
                $row = $identity->first();
            }
            if ($active) {
                $version = DB::table('rule_versions')->where('workspace_id', $workspace)->where('id', $active->rule_version_id)->first();
                $definition = json_decode($version->definition, true, flags: JSON_THROW_ON_ERROR);
            }
            if ($row && strcmp($event['occurred_at'], $row->watermark) <= 0) {
                if ($active) {
                    $this->timeline->record($workspace, $active->id, 'stale_event', $eventId);
                }
                $this->trace($workspace, $eventId, $rule->id, $version->id, 'stale');

                continue;
            }
            if ($active && isset($definition['resolve']['conditional']) && Conditions::matches($definition['resolve']['conditional'], $event)) {
                $this->close($workspace, $active->id, $eventId);
                $identity->update(['active_alert_id' => null, 'watermark' => $event['occurred_at']]);
                $this->trace($workspace, $eventId, $rule->id, $version->id, 'conditional_resolution');

                continue;
            }
            if ($event['status'] === 'recovery') {
                if ($definition['resolve']['automatic_recovery']) {
                    if ($active) {
                        $this->close($workspace, $active->id, $eventId);
                        $identity->update(['active_alert_id' => null, 'watermark' => $event['occurred_at']]);
                    } elseif ($rule->enabled) {
                        $this->watermark($workspace, $rule->id, $key, $event['occurred_at'], null, (bool) $row);
                    }
                    $this->trace($workspace, $eventId, $rule->id, $version->id, $active ? 'resolved' : 'recovery_without_active');
                } else {
                    $this->trace($workspace, $eventId, $rule->id, $version->id, 'recovery_disabled');
                }

                continue;
            }
            if (! $active && (! $rule->enabled || ! Conditions::matches($definition['match'], $event))) {
                $this->trace($workspace, $eventId, $rule->id, $version->id, 'not_matched');

                continue;
            }
            if ($active) {
                DB::table('alerts')->where('workspace_id', $workspace)->where('id', $active->id)->update(['occurrences' => $active->occurrences + 1, 'last_occurred_at' => $event['occurred_at'], 'title' => $event['title'], 'severity' => $event['severity']]);
                $identity->update(['watermark' => $event['occurred_at']]);
                $this->timeline->record($workspace, $active->id, 'occurrence', $eventId);
                $this->trace($workspace, $eventId, $rule->id, $version->id, 'deduplicated');

                continue;
            }
            $storm = $definition['storm'] ?? null;
            $suppressed = $storm && DB::table('alerts')->where('workspace_id', $workspace)->where('rule_id', $rule->id)->where('storm_suppressed', false)->where('created_at', '>', now()->subSeconds($storm['window_seconds']))->count() >= $storm['max_alerts'];
            $group = app(AlertGroups::class)->assign($workspace, $version->id, $event, $definition);
            $id = (string) Str::ulid();
            DB::table('alerts')->insert(['id' => $id, 'workspace_id' => $workspace, 'rule_id' => $rule->id, 'rule_version_id' => $version->id, 'identity_key' => $key, 'state' => 'active', 'title' => $event['title'], 'severity' => $event['severity'], 'last_occurred_at' => $event['occurred_at'], 'created_at' => now(), 'storm_suppressed' => $suppressed, 'group_id' => $group, 'expires_at' => isset($definition['resolve']['expires_after_seconds']) ? now()->addSeconds($definition['resolve']['expires_after_seconds']) : null]);
            $this->watermark($workspace, $rule->id, $key, $event['occurred_at'], $id, (bool) $row);
            $this->timeline->record($workspace, $id, 'opened', $eventId);
            if ($suppressed) {
                $this->timeline->record($workspace, $id, 'storm_suppressed', $eventId);
            } else {
                $this->delivery->create($workspace, $id, $event, $definition);
            }
            $this->trace($workspace, $eventId, $rule->id, $version->id, 'opened');
        }
    }

    private function watermark(string $workspace, string $rule, string $key, string $time, ?string $alert, bool $exists): void
    {
        $identity = ['workspace_id' => $workspace, 'rule_id' => $rule, 'identity_key' => $key];
        $values = ['watermark' => $time, 'active_alert_id' => $alert];
        if ($exists) {
            DB::table('alert_identities')->where($identity)->update($values);
        } else {
            DB::table('alert_identities')->insert($identity + $values);
        }
    }

    public function close(string $workspace, string $alert, ?string $event, ?int $actor = null): void
    {
        DB::table('alerts')->where('workspace_id', $workspace)->where('id', $alert)->update(['state' => 'resolved', 'resolved_at' => now()]);
        $this->delivery->cancel($workspace, $alert);
        $this->timeline->record($workspace, $alert, 'resolved', $event, ['actor_id' => $actor]);
        $row = DB::table('alerts')->where('workspace_id', $workspace)->where('id', $alert)->first();
        $this->delivery->recovery($workspace, $row, $event);
    }

    private function trace(string $workspace, string $event, string $rule, string $version, string $outcome): void
    {
        DB::table('rule_evaluations')->insert(['workspace_id' => $workspace, 'event_id' => $event, 'rule_id' => $rule, 'rule_version_id' => $version, 'outcome' => $outcome, 'created_at' => now()]);
    }
}
