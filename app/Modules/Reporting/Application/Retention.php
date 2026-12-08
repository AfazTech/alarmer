<?php

namespace App\Modules\Reporting\Application;

use App\Models\User;
use App\Modules\Identity\Application\Audit;
use Illuminate\Support\Facades\DB;

final class Retention
{
    public function __construct(private Reports $reports, private Audit $audit) {}

    public function configure(User $actor, string $workspace, ?int $days): void
    {
        $this->reports->authorize($actor, $workspace);
        validator(['days' => $days], ['days' => 'nullable|integer|min:1|max:3650'])->validate();
        DB::transaction(function () use ($actor, $workspace, $days): void {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $this->reports->authorize($actor, $workspace);
            if ($days === null) {
                DB::table('retention_settings')->where('workspace_id', $workspace)->delete();
            } else {
                DB::table('retention_settings')->updateOrInsert(['workspace_id' => $workspace], ['raw_days' => $days, 'updated_at' => now()]);
            }
            $this->audit->record($workspace, $actor->id, 'retention.configured', ['raw_days' => $days]);
        }, 3);
    }

    /** Explicitly configured workspaces only. Preserve canonical data and deduplication keys. */
    public function run(): int
    {
        $count = 0;
        DB::table('retention_settings')->orderBy('workspace_id')->chunk(50, function ($settings) use (&$count): void {
            foreach ($settings as $setting) {
                $count += DB::transaction(function () use ($setting): int {
                    DB::table('workspaces')->where('id', $setting->workspace_id)->lockForUpdate()->first();
                    $current = DB::table('retention_settings')->where('workspace_id', $setting->workspace_id)->first();
                    if (! $current) {
                        return 0;
                    }
                    $query = DB::table('ingress_events')->where('workspace_id', $current->workspace_id)->where('state', 'normalized')->whereNotNull('raw_encrypted')->where('received_at', '<', now()->subDays($current->raw_days));
                    $ids = (clone $query)->orderBy('id')->limit(500)->pluck('id');
                    $removed = $query->whereIn('id', $ids)->update(['raw_encrypted' => null]);
                    if ($removed) {
                        $this->audit->record($current->workspace_id, null, 'retention.raw_pruned', ['count' => $removed]);
                    }

                    return $removed;
                }, 3);
            }
        });

        return $count;
    }
}
