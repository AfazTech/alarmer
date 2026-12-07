<?php

namespace App\Contracts;

use App\Models\User;
use App\Modules\Identity\Domain\MembershipRole;

interface WorkspaceAuthorization
{
    public function role(User $user, string $workspaceId): ?MembershipRole;

    public function allows(User $user, string $workspaceId, MembershipRole ...$roles): bool;
}
