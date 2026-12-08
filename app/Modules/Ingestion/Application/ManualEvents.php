<?php

namespace App\Modules\Ingestion\Application;

use App\Contracts\WorkspaceAuthorization;
use App\Models\User;
use App\Modules\Identity\Application\Audit;
use App\Modules\Identity\Domain\MembershipRole;
use App\Modules\Ingestion\Domain\CanonicalEvent;
use Illuminate\Support\Facades\DB;

final class ManualEvents
{
    public function __construct(private WorkspaceAuthorization $access, private AcceptEvent $accept, private Audit $audit) {}

    public function authorize(User $actor, string $workspace): void
    {
        abort_unless($this->access->allows($actor, $workspace, MembershipRole::Owner, MembershipRole::Admin, MembershipRole::Operator), 403);
    }

    public function submit(User $actor, string $workspace, string $source, array $input): array
    {
        $this->authorize($actor, $workspace);
        validator($input, [
            'event_id' => 'required|string|max:200', 'external_alert_id' => 'required|string|max:200',
            'type' => 'required|string|max:100', 'title' => 'required|string|max:255',
            'message' => 'nullable|string|max:8192', 'severity' => 'required|in:unknown,info,warning,error,critical',
            'status' => 'required|in:firing,recovery', 'occurred_at' => 'required|string|max:40',
            'resource' => 'nullable|string|max:255',
        ])->validate();
        $event = ['schema_version' => '1.0', 'metadata' => (object) ['submitted_by' => (string) $actor->id]];
        foreach (['event_id', 'external_alert_id', 'type', 'title', 'message', 'severity', 'status', 'occurred_at', 'resource'] as $key) {
            if (isset($input[$key])) {
                $event[$key] = $input[$key];
            }
        }

        return DB::transaction(function () use ($actor, $workspace, $source, $event): array {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $this->authorize($actor, $workspace);
            $result = $this->accept->acceptManual($workspace, $source, CanonicalEvent::stableJson($event));
            if (! $result['duplicate']) {
                $this->audit->record($workspace, $actor->id, 'manual_event.submitted', ['source_id' => $source, 'event_id' => $result['id']]);
            }

            return $result;
        }, 3);
    }
}
