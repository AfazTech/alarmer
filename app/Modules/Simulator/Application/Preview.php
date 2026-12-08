<?php

namespace App\Modules\Simulator\Application;

use App\Contracts\WorkspaceAuthorization;
use App\Models\User;
use App\Modules\Adapters\Application\Adapters;
use App\Modules\Contacts\Application\Directory;
use App\Modules\Delivery\Application\ChannelRegistry;
use App\Modules\Delivery\Application\ManagedProfiles;
use App\Modules\Identity\Domain\MembershipRole;
use App\Modules\Ingestion\Domain\CanonicalEvent;
use App\Modules\Rules\Domain\Conditions;
use App\Modules\Rules\Domain\LinearPolicy;
use App\Modules\Templates\Application\Templates;
use App\Modules\Templates\Domain\Renderer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Read-only projection. Never calls the live engine, queue, provider or reservation services. */
final class Preview
{
    public function __construct(private WorkspaceAuthorization $access, private Adapters $adapters, private ChannelRegistry $channels) {}

    public function authorize(User $actor, string $workspace): void
    {
        abort_unless($this->access->allows($actor, $workspace, MembershipRole::Owner, MembershipRole::Admin), 403);
    }

    public function run(User $actor, string $workspace, array $input): array
    {
        $this->authorize($actor, $workspace);
        $data = validator($input, [
            'rule_id' => 'required|string|size:26',
            'revision' => 'nullable|integer|min:1',
            'mode' => 'required|in:canonical,source,historical',
            'payload' => 'required_unless:mode,historical|nullable|string|max:65536',
            'receipt_id' => 'required_if:mode,historical|nullable|string|size:26',
            'ack_after_seconds' => 'nullable|integer|min:0|max:604800',
            'silenced_for_seconds' => 'nullable|integer|min:0|max:604800',
        ])->validate();

        $rule = DB::table('rules')->where('workspace_id', $workspace)->where('id', $data['rule_id'])->first();
        abort_unless($rule, 404);
        $version = DB::table('rule_versions')->where('workspace_id', $workspace)->where('rule_id', $rule->id)->where('revision', $data['revision'] ?? $rule->active_revision)->first();
        abort_unless($version, 404);
        $source = DB::table('sources')->where('workspace_id', $workspace)->where('id', $rule->source_id)->first();
        abort_unless($source, 404);
        $definition = json_decode($version->definition, true, flags: JSON_THROW_ON_ERROR);
        $at = now()->utc();
        $revision = 'canonical:1.0';
        if ($data['mode'] === 'historical') {
            $receipt = DB::table('ingress_events')->where('workspace_id', $workspace)->where('source_id', $source->id)->where('id', $data['receipt_id'])->first(['canonical', 'adapter_revision', 'received_at', 'content_pruned_at']);
            abort_unless($receipt, 404);
            abort_if($receipt->content_pruned_at !== null, 410, 'Historical content expired under the workspace retention policy.');
            $event = CanonicalEvent::decode($receipt->canonical);
            $revision = $receipt->adapter_revision;
            $at = Carbon::parse($receipt->received_at, 'UTC');
        } elseif ($data['mode'] === 'source') {
            [$event, $revision] = $this->adapters->normalize($workspace, $source->id, $source->transport, $data['payload']);
        } else {
            $event = CanonicalEvent::decode($data['payload']);
        }
        // Match the associative array representation used by the ingress worker.
        $event = json_decode(CanonicalEvent::stableJson($event), true, flags: JSON_THROW_ON_ERROR);
        $identity = array_map(fn ($path) => Conditions::value($event, $path), $definition['identity']);
        $match = Conditions::matches($definition['match'], $event);
        $validIdentity = ! array_filter($identity, fn ($value) => ! is_scalar($value) || $value === '');
        $outcome = ! $validIdentity ? 'missing_identity' : ($event['status'] === 'recovery' ? ($definition['resolve']['automatic_recovery'] ? 'recovery_without_active' : 'recovery_disabled') : ((! $source->enabled && $data['mode'] !== 'historical') ? 'source_disabled' : (! $rule->enabled || ! $match ? 'not_matched' : 'would_open')));
        $result = [
            'mode' => 'dry_run', 'input_mode' => $data['mode'], 'rule_id' => $rule->id, 'revision' => $version->revision, 'adapter_revision' => $revision,
            'anchor_at' => $at->toIso8601String(), 'event' => $event, 'outcome' => $outcome,
            'source_enabled' => (bool) $source->enabled, 'rule_enabled' => (bool) $rule->enabled,
            'identity_valid' => $validIdentity, 'match' => $this->condition($definition['match'], $event),
            'decisions' => [], 'steps' => [], 'estimated_cost' => null, 'external_sends' => 0,
            'assumptions' => ['Empty sandbox: no existing alert, watermark or storm history.', 'Historical receipt uses stored canonical event, selected rule revision and current destination/rotation configuration.', 'Nominal timing only; no provider reservations, retries, grouping batches or actual receipts are simulated.', 'No monetary tariff is configured; cost is unknown.'],
        ];
        if ($outcome !== 'would_open') {
            return $result;
        }
        $anchor = $at->copy();
        if (isset($definition['grouping'])) {
            $values = array_map(fn ($path) => Conditions::value($event, $path), $definition['grouping']['paths']);
            if (! array_filter($values, fn ($value) => ! is_scalar($value) || $value === '')) {
                $window = $definition['grouping']['window_seconds'];
                $anchor = Carbon::createFromTimestampUTC((intdiv($at->getTimestamp(), $window) + 1) * $window);
            }
        }
        $plan = LinearPolicy::plan($definition);
        $states = [];
        $context = function (Carbon $due) use ($at, $event, $data): array {
            $seconds = $due->getTimestamp() - $at->getTimestamp();

            return $event + ['alert' => ['acknowledged' => isset($data['ack_after_seconds']) && $seconds >= $data['ack_after_seconds'], 'silenced' => $seconds < ($data['silenced_for_seconds'] ?? 0), 'state' => 'active', 'severity' => $event['severity'], 'occurrences' => 1]];
        };
        $expired = fn (Carbon $due): bool => isset($definition['resolve']['expires_after_seconds']) && $due->getTimestamp() >= $at->getTimestamp() + $definition['resolve']['expires_after_seconds'];
        foreach ($plan['decisions'] as $decision) {
            $due = $anchor->copy()->addSeconds($decision['offset']);
            $trace = $this->condition($decision['expression'], $context($due));
            $state = ! $this->guards($decision['guards'], $states) || $expired($due) ? 'cancelled' : ($trace['matched'] ? 'true' : 'false');
            $states[$decision['key']] = $state;
            $result['decisions'][] = ['key' => $decision['key'], 'due_at' => $due->toIso8601String(), 'outcome' => $state, 'condition' => $trace];
        }
        foreach ($plan['steps'] as $step) {
            $due = $anchor->copy()->addSeconds($step['offset']);
            $state = $context($due)['alert'];
            $reason = ! $this->guards($step['guards'], $states) ? 'branch_not_selected' : ($expired($due) ? 'expired' : ($step['stop_on_ack'] && $state['acknowledged'] ? 'acknowledged' : null));
            $recipient = $step['recipient'];
            $ids = $recipient === null ? [$step['destination']] : Directory::destinations($workspace, $recipient['kind'], $recipient['id'], $due);
            $base = ['key' => $step['key'], 'due_at' => $due->toIso8601String(), 'fallback_destination_id' => $step['fallback'], 'max_attempts' => $definition['retry']['max_attempts']];
            if ($ids === [] || count($ids) > 10) {
                $result['steps'][] = $base + ['outcome' => 'recipient_unavailable'];

                continue;
            }
            $template = Templates::snapshot($workspace, $step);
            foreach ($ids as $id) {
                $destination = DB::table('destinations')->where('workspace_id', $workspace)->where('id', $id)->first(['id', 'name', 'channel', 'enabled', 'provider_instance_id']);
                if (! $destination) {
                    $result['steps'][] = $base + ['outcome' => 'destination_missing'];

                    continue;
                }
                $outcome = $reason ?? ($destination->enabled ? 'would_send' : 'destination_disabled');
                $defer = null;
                if ($outcome === 'would_send' && $destination->provider_instance_id) {
                    $provider = DB::table('provider_instances')->where('workspace_id', $workspace)->where('id', $destination->provider_instance_id)->first(['enabled', 'managed_key', 'managed_version', 'channel']);
                    if (! $provider || ! $provider->enabled || ! ManagedProfiles::active($provider)) {
                        $outcome = 'provider_unavailable';
                    }
                }
                if ($outcome === 'would_send' && $step['respect_silence']) {
                    $maintenance = DB::table('maintenance_windows')->where('workspace_id', $workspace)->where('enabled', true)->where('starts_at', '<=', $due)->where('ends_at', '>', $due)->max('ends_at');
                    if ($state['silenced'] || $maintenance) {
                        $outcome = 'would_defer';
                        $defer = max($state['silenced'] ? $at->copy()->addSeconds($data['silenced_for_seconds'])->toIso8601String() : '', $maintenance ? Carbon::parse($maintenance, 'UTC')->toIso8601String() : '');
                    }
                }
                $preview = null;
                if (in_array($outcome, ['would_send', 'would_defer'], true)) {
                    $payload = ['event' => $event, 'alert_id' => 'simulation'];
                    try {
                        $rendered = $template === null ? null : Renderer::render($template, $destination->channel, $payload + ['alert' => $state + ['id' => 'simulation'], 'delivery' => ['id' => 'simulation']]);
                        if ($rendered !== null) {
                            $payload['rendered'] = $rendered;
                        }
                        $preview = $destination->channel === 'webhook' ? ($rendered['json'] ?? $payload) : ['body' => ChannelRegistry::message($payload)] + ($destination->channel === 'email' ? ['subject' => $rendered['subject'] ?? $event['title']] : []);
                        $limit = $this->channels->capabilities()[$destination->channel]['max_body'] ?? 16384;
                        if (isset($preview['body']) && mb_strlen($preview['body']) > $limit) {
                            $outcome = 'body_limit';
                        }
                    } catch (ValidationException|\JsonException) {
                        $outcome = 'template_invalid_output';
                    }
                }
                // Bound result size even for many destinations/large webhook payloads.
                $encoded = $preview === null ? null : json_encode($preview, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                $result['steps'][] = $base + ['destination_id' => $destination->id, 'name' => $destination->name, 'channel' => $destination->channel, 'outcome' => $outcome, 'defer_until' => $defer, 'preview' => $encoded === null ? null : mb_strcut($encoded, 0, 2048), 'preview_truncated' => $encoded !== null && strlen($encoded) > 2048, 'preview_sha256' => $encoded === null ? null : hash('sha256', $encoded)];
            }
        }

        return $result;
    }

    private function guards(array $guards, array $states): bool
    {
        foreach ($guards as $key => $expected) {
            if (($states[$key] ?? null) !== ($expected ? 'true' : 'false')) {
                return false;
            }
        }

        return true;
    }

    private function condition(array $node, array $event): array
    {
        return ['op' => $node['op'], 'matched' => Conditions::matches($node, $event)] + (isset($node['args']) ? ['children' => array_map(fn ($child) => $this->condition($child, $event), $node['args'])] : ['path' => $node['path']]);
    }
}
