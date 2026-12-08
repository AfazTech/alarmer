<?php

namespace App\Modules\Ingestion\Application;

use App\Contracts\WorkspaceAuthorization;
use App\Models\User;
use App\Modules\Identity\Application\Audit;
use App\Modules\Identity\Domain\MembershipRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Sources
{
    public function __construct(private WorkspaceAuthorization $access, private Audit $audit) {}

    public function create(User $actor, string $workspace, string $name, string $transport): array
    {
        validator(compact('name', 'transport'), ['name' => 'required|string|max:100', 'transport' => 'required|in:native,webhook,manual,email,telegram,bale,sms'])->validate();

        return DB::transaction(function () use ($actor, $workspace, $name, $transport): array {
            $this->lockManager($actor, $workspace);
            $id = (string) Str::ulid();
            $token = 'als_'.bin2hex(random_bytes(32));
            DB::table('sources')->insert(['id' => $id, 'workspace_id' => $workspace, 'name' => $name, 'transport' => $transport, 'token_hash' => hash('sha256', $token), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
            $this->audit->record($workspace, $actor->id, 'source.created', ['source_id' => $id]);

            return ['id' => $id, 'token' => $transport === 'manual' ? null : $token, 'transport' => $transport];
        }, 3);
    }

    public function rotate(User $actor, string $workspace, string $id): array
    {
        return DB::transaction(function () use ($actor, $workspace, $id): array {
            $this->lockManager($actor, $workspace);
            $source = DB::table('sources')->where('workspace_id', $workspace)->where('id', $id)->lockForUpdate()->first();
            abort_unless($source, 404);
            abort_if(in_array($source->transport, ['schedule', 'manual'], true), 422, 'Internal sources have no external token.');
            $token = 'als_'.bin2hex(random_bytes(32));
            DB::table('sources')->where('workspace_id', $workspace)->where('id', $id)->update(['token_hash' => hash('sha256', $token), 'updated_at' => now()]);
            $this->audit->record($workspace, $actor->id, 'source.rotated', ['source_id' => $id]);

            return ['id' => $id, 'token' => $token, 'transport' => $source->transport];
        }, 3);
    }

    public function toggle(User $actor, string $workspace, string $id): void
    {
        DB::transaction(function () use ($actor, $workspace, $id): void {
            $this->lockManager($actor, $workspace);
            $source = DB::table('sources')->where('workspace_id', $workspace)->where('id', $id)->lockForUpdate()->first();
            abort_unless($source, 404);
            abort_if($source->transport === 'schedule', 422, 'Internal sources are managed by the scheduler.');
            DB::table('sources')->where('workspace_id', $workspace)->where('id', $id)->update(['enabled' => ! $source->enabled, 'updated_at' => now()]);
            $this->audit->record($workspace, $actor->id, 'source.toggled', ['source_id' => $id, 'enabled' => ! $source->enabled]);
        }, 3);
    }

    private function lockManager(User $actor, string $workspace): void
    {
        DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
        abort_unless($this->access->allows($actor, $workspace, MembershipRole::Owner, MembershipRole::Admin), 403);
    }
}
