<?php

namespace App\Modules\Identity\Domain;

enum MembershipRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Operator = 'operator';
    case Viewer = 'viewer';
}
