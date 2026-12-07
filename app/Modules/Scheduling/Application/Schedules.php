<?php

namespace App\Modules\Scheduling\Application;

use App\Contracts\WorkspaceAuthorization;
use App\Models\User;
use App\Modules\Identity\Application\Audit;
use App\Modules\Identity\Domain\MembershipRole;
use App\Modules\Ingestion\Domain\CanonicalEvent;
use App\Modules\Scheduling\Domain\ScheduleClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class Schedules
{
    public function __construct(private WorkspaceAuthorization $access, private Audit $audit) {}

    public function create(User $actor, string $workspace, array $input): string
    {
        $this->authorize($actor, $workspace);
        validator($input, [
            'name' => 'required|string|max:100', 'kind' => 'required|in:cron,interval,once',
            'timezone' => 'required|string|max:64', 'missed_policy' => 'required|in:skip,catch_up',
            'title' => 'required|string|max:255', 'message' => 'nullable|string|max:8192',
            'severity' => 'required|in:unknown,info,warning,error,critical',
            'interval_seconds' => 'nullable|integer|min:60|max:31536000', 'cron' => 'nullable|string|max:100', 'once_at' => 'nullable|string|max:40',
        ])->validate();
        $definition = ScheduleClock::definition($input);
        $now = ScheduleClock::date(ScheduleClock::utc(now()));
        try {
            $next = ScheduleClock::next($input['kind'], $definition, $input['timezone'], $now);
        } catch (\RuntimeException) {
            throw ValidationException::withMessages(['cron' => 'No future cron occurrence found.']);
        }
        if ($next === null) {
            throw ValidationException::withMessages(['once_at' => 'Choose a future time.']);
        }
        $event = ['schema_version' => '1.0', 'type' => 'schedule.reminder', 'title' => $input['title'], 'severity' => $input['severity'], 'status' => 'firing'];
        if (! empty($input['message'])) {
            $event['message'] = $input['message'];
        }
        CanonicalEvent::decode(CanonicalEvent::stableJson($event + ['event_id' => 'validation', 'occurred_at' => $now->format('Y-m-d\TH:i:s\Z')]));

        return DB::transaction(function () use ($actor, $workspace, $input, $definition, $event, $next): string {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $this->authorize($actor, $workspace);
            $id = (string) Str::ulid();
            $source = (string) Str::ulid();
            DB::table('sources')->insert(['id' => $source, 'workspace_id' => $workspace, 'name' => $input['name'], 'transport' => 'schedule', 'token_hash' => hash('sha256', random_bytes(32)), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('schedules')->insert(['id' => $id, 'workspace_id' => $workspace, 'source_id' => $source, 'name' => $input['name'], 'kind' => $input['kind'], 'timezone' => $input['timezone'], 'definition' => json_encode($definition, JSON_THROW_ON_ERROR), 'event' => json_encode($event, JSON_THROW_ON_ERROR), 'missed_policy' => $input['missed_policy'], 'next_at' => $next, 'created_at' => now(), 'updated_at' => now()]);
            $this->audit->record($workspace, $actor->id, 'schedule.created', ['schedule_id' => $id, 'source_id' => $source]);

            return $id;
        }, 3);
    }

    public function toggle(User $actor, string $workspace, string $id): void
    {
        DB::transaction(function () use ($actor, $workspace, $id): void {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $this->authorize($actor, $workspace);
            $row = DB::table('schedules')->where('workspace_id', $workspace)->where('id', $id)->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_if(! $row->next_at, 422, 'Completed schedules cannot be enabled again.');
            DB::table('schedules')->where('workspace_id', $workspace)->where('id', $id)->update(['enabled' => ! $row->enabled, 'updated_at' => now()]);
            $this->audit->record($workspace, $actor->id, 'schedule.toggled', ['schedule_id' => $id, 'enabled' => ! $row->enabled]);
        }, 3);
    }

    private function authorize(User $actor, string $workspace): void
    {
        abort_unless($this->access->allows($actor, $workspace, MembershipRole::Owner, MembershipRole::Admin), 403);
    }
}
