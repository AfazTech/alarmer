<?php

namespace App\Modules\Identity\Application;

use App\Contracts\WorkspaceAuthorization;
use App\Models\User;
use App\Modules\Identity\Domain\MembershipRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Members
{
    public function __construct(private WorkspaceAuthorization $access, private Audit $audit) {}

    public function assign(User $actor, string $workspace, string $email, MembershipRole $role): void
    {
        DB::transaction(function () use ($actor, $workspace, $email, $role): void {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            abort_unless($this->access->allows($actor, $workspace, MembershipRole::Owner), 403);
            abort_if($role === MembershipRole::Owner, 403);
            $user = User::where('email', strtolower($email))->first();
            if (! $user) {
                throw ValidationException::withMessages(['email' => 'Account is not provisioned.']);
            }
            abort_if($this->access->role($user, $workspace) === MembershipRole::Owner, 403);
            $existing = DB::table('memberships')->where('workspace_id', $workspace)->where('user_id', $user->id);
            if ($existing->exists()) {
                $existing->update(['role' => $role->value, 'updated_at' => now()]);
            } else {
                DB::table('memberships')->insert(['workspace_id' => $workspace, 'user_id' => $user->id, 'role' => $role->value, 'created_at' => now(), 'updated_at' => now()]);
            }
            if ($role !== MembershipRole::Admin) {
                $this->revokeKeys($workspace, $user->id);
            }
            $this->audit->record($workspace, $actor->id, 'membership.assigned', ['user_id' => $user->id, 'role' => $role->value]);
        });
    }

    public function remove(User $actor, string $workspace, int $member): void
    {
        DB::transaction(function () use ($actor, $workspace, $member): void {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            abort_unless($this->access->allows($actor, $workspace, MembershipRole::Owner), 403);
            $user = User::findOrFail($member);
            abort_if($this->access->role($user, $workspace) === MembershipRole::Owner, 403);
            $deleted = DB::table('memberships')->where('workspace_id', $workspace)->where('user_id', $member)->delete();
            abort_unless($deleted, 404);
            $this->revokeKeys($workspace, $member);
            $this->audit->record($workspace, $actor->id, 'membership.removed', ['user_id' => $member]);
        });
    }

    private function revokeKeys(string $workspace, int $user): void
    {
        DB::table('api_keys')->where('workspace_id', $workspace)->where('user_id', $user)->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
    }
}
