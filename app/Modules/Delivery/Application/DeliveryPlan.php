<?php

namespace App\Modules\Delivery\Application;

use App\Modules\Alerts\Application\Timeline;
use App\Modules\Contacts\Application\Directory;
use App\Modules\Rules\Domain\LinearPolicy;
use App\Modules\Templates\Application\Templates;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DeliveryPlan
{
    public function create(string $workspace, string $alert, array $event, array $definition): void
    {
        $anchor = now();
        $group = DB::table('alerts as a')->join('alert_groups as g', function ($join): void {
            $join->on('a.workspace_id', '=', 'g.workspace_id')->on('a.group_id', '=', 'g.id');
        })->where('a.workspace_id', $workspace)->where('a.id', $alert)->value('g.ends_at');
        if ($group) {
            $anchor = Carbon::parse($group);
        }
        $plan = LinearPolicy::plan($definition);
        foreach ($plan['decisions'] as $decision) {
            DB::table('policy_decisions')->insert([
                'id' => (string) Str::ulid(), 'workspace_id' => $workspace, 'alert_id' => $alert,
                'decision_key' => $decision['key'], 'guards' => json_encode($decision['guards'], JSON_THROW_ON_ERROR),
                'expression' => json_encode($decision['expression'], JSON_THROW_ON_ERROR), 'event' => json_encode($event, JSON_THROW_ON_ERROR),
                'due_at' => $anchor->copy()->addSeconds($decision['offset']),
            ]);
        }
        foreach ($plan['steps'] as $step) {
            $template = Templates::snapshot($workspace, $step);
            $due = $anchor->copy()->addSeconds($step['offset']);
            $recipient = $step['recipient'];
            $destinations = $recipient === null ? [$step['destination']] : Directory::destinations($workspace, $recipient['kind'], $recipient['id'], $due);
            if ($destinations === [] || count($destinations) > 10) {
                app(Timeline::class)->record($workspace, $alert, 'policy.recipient_unavailable', details: ['step' => $step['key'], 'reason' => $destinations === [] ? 'no_enabled_destination' : 'recipient_limit']);

                continue;
            }
            foreach ($destinations as $destination) {
                DB::table('deliveries')->insert([
                    'id' => (string) Str::ulid(), 'workspace_id' => $workspace, 'alert_id' => $alert,
                    'destination_id' => $destination, 'state' => $step['guards'] === [] ? 'queued' : 'blocked', 'guards' => json_encode($step['guards'], JSON_THROW_ON_ERROR),
                    'priority' => $definition['priority'] ?? 0, 'fallback_destination_id' => $step['fallback'],
                    'step_key' => $step['key'], 'stop_on_ack' => $step['stop_on_ack'], 'respect_silence' => $step['respect_silence'],
                    'payload' => json_encode(['alert_id' => $alert, 'event' => $event] + ($step['interactive'] && ! empty($definition['actions']['acknowledge']) ? ['interactive' => true] : []) + ($template === null ? [] : ['template' => $template]), JSON_THROW_ON_ERROR),
                    'max_attempts' => $definition['retry']['max_attempts'], 'backoff_seconds' => $definition['retry']['backoff_seconds'],
                    'due_at' => $due, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function recovery(string $workspace, object $alert, ?string $eventId): void
    {
        $version = DB::table('rule_versions')->where('workspace_id', $workspace)->where('id', $alert->rule_version_id)->first();
        $definition = json_decode($version->definition, true, flags: JSON_THROW_ON_ERROR);
        $resolve = $definition['resolve'];
        if (! isset($resolve['recovery_destinations'])) {
            return;
        }
        if ($eventId === null) {
            $eventId = DB::table('alert_timeline')->where('workspace_id', $workspace)->where('alert_id', $alert->id)->whereIn('action', ['opened', 'occurrence'])->whereNotNull('event_id')->orderByDesc('id')->value('event_id');
        }
        $canonical = DB::table('ingress_events')->where('workspace_id', $workspace)->where('id', $eventId)->value('canonical');
        $event = $canonical ? json_decode($canonical, true, flags: JSON_THROW_ON_ERROR) : ['title' => $alert->title, 'severity' => $alert->severity];
        $event['status'] = 'recovery';
        $template = Templates::snapshot($workspace, ['template' => $resolve['recovery_template'] ?? null, 'template_version_id' => $resolve['recovery_template_version_id'] ?? null]);
        foreach ($resolve['recovery_destinations'] as $destination) {
            DB::table('deliveries')->insert([
                'id' => (string) Str::ulid(), 'workspace_id' => $workspace, 'alert_id' => $alert->id,
                'destination_id' => $destination, 'state' => 'queued', 'phase' => 'recovery', 'step_key' => 'recovery:0',
                'priority' => $definition['priority'] ?? 0, 'stop_on_ack' => false, 'respect_silence' => $resolve['recovery_respect_silence'] ?? true,
                'payload' => json_encode(['alert_id' => $alert->id, 'phase' => 'recovery', 'event' => $event] + ($template === null ? [] : ['template' => $template]), JSON_THROW_ON_ERROR),
                'max_attempts' => $definition['retry']['max_attempts'], 'backoff_seconds' => $definition['retry']['backoff_seconds'],
                'due_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function cancel(string $workspace, string $alert): void
    {
        DB::table('policy_decisions')->where('workspace_id', $workspace)->where('alert_id', $alert)->where('state', 'pending')->update(['state' => 'cancelled', 'decided_at' => now()]);
        DB::table('deliveries')->where('workspace_id', $workspace)->where('alert_id', $alert)->whereIn('state', ['queued', 'retryable_failure', 'blocked'])->update(['state' => 'cancelled', 'lease_until' => null, 'updated_at' => now()]);
    }

    public function stopAcknowledged(string $workspace, string $alert): int
    {
        return DB::table('deliveries')->where('workspace_id', $workspace)->where('alert_id', $alert)->where('stop_on_ack', true)->whereIn('state', ['queued', 'retryable_failure', 'blocked'])->update(['state' => 'cancelled', 'lease_until' => null, 'updated_at' => now()]);
    }
}
