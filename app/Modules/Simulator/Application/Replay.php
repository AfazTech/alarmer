<?php

namespace App\Modules\Simulator\Application;

use App\Models\User;
use App\Modules\Ingestion\Domain\CanonicalEvent;
use App\Modules\Rules\Domain\Conditions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class Replay
{
    public function __construct(private Preview $preview) {}

    /** A bounded in-memory lifecycle replay; production rows are read, never mutated. */
    public function run(User $actor, string $workspace, array $input): array
    {
        $this->preview->authorize($actor, $workspace);
        $data = validator($input, [
            'rule_id' => 'required|string|size:26',
            'revision' => 'nullable|integer|min:1',
            'receipt_ids' => 'required|array|min:1|max:20',
            'receipt_ids.*' => 'required|string|size:26|distinct',
        ])->validate();
        abort_unless(array_is_list($data['receipt_ids']), 422);
        $rule = DB::table('rules')->where('workspace_id', $workspace)->where('id', $data['rule_id'])->first();
        abort_unless($rule, 404);
        $version = DB::table('rule_versions')->where('workspace_id', $workspace)->where('rule_id', $rule->id)->where('revision', $data['revision'] ?? $rule->active_revision)->first();
        abort_unless($version, 404);
        $definition = json_decode($version->definition, true, flags: JSON_THROW_ON_ERROR);
        $rows = DB::table('ingress_events')->where('workspace_id', $workspace)->where('source_id', $rule->source_id)->whereIn('id', $data['receipt_ids'])->orderBy('received_at')->orderBy('id')->get(['id', 'canonical', 'received_at', 'adapter_revision', 'content_pruned_at']);
        abort_unless($rows->count() === count($data['receipt_ids']), 404, 'One or more receipts are unavailable for this source.');
        abort_if($rows->contains(fn ($row) => $row->content_pruned_at !== null), 410, 'One or more historical receipts expired under the workspace retention policy.');
        $identities = [];
        $generations = [];
        $trace = [];
        $opened = [];
        foreach ($rows as $receipt) {
            $at = Carbon::parse($receipt->received_at, 'UTC');
            $epoch = $at->getTimestamp();
            $instant = $at->utc()->format('Y-m-d\TH:i:s.u\Z');
            $event = json_decode(CanonicalEvent::stableJson(CanonicalEvent::decode($receipt->canonical)), true, flags: JSON_THROW_ON_ERROR);
            $values = array_map(fn ($path) => Conditions::value($event, $path), $definition['identity']);
            $entry = ['receipt_id' => $receipt->id, 'event_id' => $event['event_id'], 'adapter_revision' => $receipt->adapter_revision, 'received_at' => $instant, 'occurred_at' => $event['occurred_at']];
            // Expire sandbox generations as the replay clock advances.
            foreach ($identities as $key => $identity) {
                if ($identity['active'] !== null && $generations[$identity['active']]['expires_epoch'] !== null && $generations[$identity['active']]['expires_epoch'] <= $epoch) {
                    $index = $identity['active'];
                    $expiry = $generations[$index]['expires_epoch'];
                    $this->close($generations[$index], 'expired', Carbon::createFromTimestampUTC($expiry));
                    $identities[$key] = ['active' => null, 'watermark' => max($identity['watermark'], Carbon::createFromTimestampUTC($expiry)->format('Y-m-d\TH:i:s.u\Z'))];
                }
            }
            if (array_filter($values, fn ($v) => ! is_scalar($v) || $v === '') !== []) {
                $trace[] = $entry + ['outcome' => 'missing_identity'];

                continue;
            }
            $key = hash('sha256', json_encode($values, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
            $identity = $identities[$key] ?? ['active' => null, 'watermark' => null];
            $index = $identity['active'];
            if ($identity['watermark'] !== null && strcmp($event['occurred_at'], $identity['watermark']) <= 0) {
                $trace[] = $entry + ['outcome' => 'stale', 'generation' => $index];

                continue;
            }
            $conditional = $index !== null && isset($definition['resolve']['conditional']) && Conditions::matches($definition['resolve']['conditional'], $event);
            if ($conditional || $event['status'] === 'recovery') {
                if ($conditional || $definition['resolve']['automatic_recovery']) {
                    if ($index !== null) {
                        $this->close($generations[$index], 'resolved', $at);
                        $generations[$index]['recovery_destination_ids'] = $definition['resolve']['recovery_destinations'] ?? [];
                    }
                    if ($index !== null || $rule->enabled) {
                        $identities[$key] = ['active' => null, 'watermark' => $event['occurred_at']];
                    }
                    $outcome = $conditional ? 'conditional_resolution' : ($index === null ? 'recovery_without_active' : 'resolved');
                } else {
                    $outcome = 'recovery_disabled';
                }
                $trace[] = $entry + ['outcome' => $outcome, 'generation' => $index];

                continue;
            }
            if ($index !== null) {
                $generations[$index]['occurrences']++;
                $generations[$index]['last_title'] = $event['title'];
                $identities[$key]['watermark'] = $event['occurred_at'];
                $trace[] = $entry + ['outcome' => 'deduplicated', 'generation' => $index];

                continue;
            }
            if (! $rule->enabled || ! Conditions::matches($definition['match'], $event)) {
                $trace[] = $entry + ['outcome' => 'not_matched'];

                continue;
            }
            $storm = $definition['storm'] ?? null;
            $suppressed = $storm && count(array_filter($opened, fn ($time) => $time > $epoch - $storm['window_seconds'])) >= $storm['max_alerts'];
            if (! $suppressed) {
                $opened[] = $epoch;
            }
            $index = count($generations);
            $projection = $suppressed ? ['steps' => [], 'decisions' => []] : $this->preview->run($actor, $workspace, ['rule_id' => $rule->id, 'revision' => $version->revision, 'mode' => 'historical', 'receipt_id' => $receipt->id]);
            // Do not return hundreds of rendered message bodies from historical data.
            $steps = array_map(function ($step) {
                unset($step['preview'], $step['preview_truncated'], $step['preview_sha256']);

                return $step;
            }, $projection['steps']);
            $generations[] = ['index' => $index, 'opening_receipt_id' => $receipt->id, 'state' => 'active', 'occurrences' => 1, 'last_title' => $event['title'], 'opened_at' => $instant, 'closed_at' => null, 'expires_epoch' => isset($definition['resolve']['expires_after_seconds']) ? $epoch + $definition['resolve']['expires_after_seconds'] : null, 'storm_suppressed' => $suppressed, 'steps' => $steps, 'decisions' => array_map(fn ($d) => ['key' => $d['key'], 'due_at' => $d['due_at'], 'outcome' => $d['outcome']], $projection['decisions']), 'recovery_destination_ids' => []];
            $identities[$key] = ['active' => $index, 'watermark' => $event['occurred_at']];
            $trace[] = $entry + ['outcome' => $suppressed ? 'storm_suppressed' : 'opened', 'generation' => $index];
        }
        foreach ($generations as &$generation) {
            unset($generation['expires_epoch']);
        }
        unset($generation);

        return ['mode' => 'historical_replay', 'rule_id' => $rule->id, 'revision' => $version->revision, 'external_sends' => 0, 'estimated_cost' => null, 'trace' => $trace, 'generations' => $generations, 'assumptions' => ['Empty sandbox, receipt order by received_at then ID; selected revision stays fixed.', 'Original source receipts may be replayed even if the source is disabled; current rule enabled state and current recipients/templates are used.', 'Nominal opening-event policy projection; no acknowledgement history, provider I/O, retries, grouping batches or actual receipts. Future sends are cancelled at simulated closure.']];
    }

    private function close(array &$generation, string $state, Carbon $at): void
    {
        $generation['state'] = $state;
        $generation['closed_at'] = $at->toIso8601String();
        foreach ($generation['steps'] as &$step) {
            $due = $step['defer_until'] ?? $step['due_at'];
            if (in_array($step['outcome'], ['would_send', 'would_defer'], true) && Carbon::parse($due)->gte($at)) {
                $step['outcome'] = 'cancelled_on_'.$state;
            }
        }
        unset($step);
        foreach ($generation['decisions'] as &$decision) {
            if (Carbon::parse($decision['due_at'])->gte($at)) {
                $decision['outcome'] = 'cancelled';
            }
        }
        unset($decision);
    }
}
