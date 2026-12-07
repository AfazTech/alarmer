<?php

namespace App\Modules\Identity\Application;

use App\Models\User;
use App\Modules\Identity\Domain\MembershipRole;
use Illuminate\Support\Facades\DB;

final class WorkspaceAccess
{
    public function role(User $user, string $workspaceId): ?MembershipRole
    {
        $role = DB::table('memberships')
            ->where('workspace_id', $workspaceId)
            ->where('user_id', $user->getKey())
            ->value('role');

        return is_string($role) ? MembershipRole::tryFrom($role) : null;
    }

    public function allows(User $user, string $workspaceId, MembershipRole ...$roles): bool
    {
        return in_array($this->role($user, $workspaceId), $roles, true);
    }
}
