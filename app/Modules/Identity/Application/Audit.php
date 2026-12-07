<?php

namespace App\Modules\Identity\Application;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Audit
{
    public function record(string $workspace, ?int $actor, string $action, array $details = []): void
    {
        DB::table('audit_logs')->insert([
            'id' => (string) Str::ulid(),
            'workspace_id' => $workspace,
            'actor_id' => $actor,
            'action' => $action,
            'details' => json_encode($details, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
