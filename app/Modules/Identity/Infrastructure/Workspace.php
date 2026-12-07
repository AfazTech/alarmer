<?php

namespace App\Modules\Identity\Infrastructure;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $name
 */
class Workspace extends Model
{
    use HasUlids;

    protected $fillable = ['name'];
}
