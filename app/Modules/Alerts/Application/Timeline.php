<?php

namespace App\Modules\Alerts\Application;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Timeline
{
    public function record(string $workspace, string $alert, string $action, ?string $event = null, array $details = []): void
    {
        DB::table('alert_timeline')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $workspace, 'alert_id' => $alert, 'event_id' => $event, 'action' => $action, 'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now()]);
    }
}
