<?php

namespace App\Modules\Alerts\Application;

use App\Modules\Rules\Domain\Conditions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AlertGroups
{
    /** Caller holds the workspace lock; grouping never changes alert identity. */
    public function assign(string $workspace, string $version, array $event, array $definition): ?string
    {
        $grouping = $definition['grouping'] ?? null;
        if (! $grouping) {
            return null;
        }
        $labels = [];
        foreach ($grouping['paths'] as $path) {
            $value = Conditions::value($event, $path);
            if (! is_scalar($value) || $value === '') {
                return null;
            }
            $labels[$path] = $value;
        }
        ksort($labels, SORT_STRING);
        $seconds = $grouping['window_seconds'];
        $start = intdiv(now()->getTimestamp(), $seconds) * $seconds;
        $key = hash('sha256', json_encode([$start, $labels], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $existing = DB::table('alert_groups')->where('workspace_id', $workspace)->where('rule_version_id', $version)->where('group_key', $key)->first();
        if ($existing) {
            return $existing->id;
        }
        $id = (string) Str::ulid();
        DB::table('alert_groups')->insert(['id' => $id, 'workspace_id' => $workspace, 'rule_version_id' => $version, 'group_key' => $key, 'starts_at' => Carbon::createFromTimestampUTC($start), 'ends_at' => Carbon::createFromTimestampUTC($start + $seconds), 'labels' => json_encode($labels, JSON_THROW_ON_ERROR)]);

        return $id;
    }
}
