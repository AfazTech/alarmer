<?php

namespace App\Modules\Identity\Application;

use App\Models\User;
use App\Modules\Identity\Infrastructure\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class InitializeOwner
{
    public function __construct(private Audit $audit) {}

    public function execute(string $name, string $email, string $password, string $workspace): User
    {
        validator(compact('name', 'email', 'password', 'workspace'), [
            'name' => 'required|string|max:100',
            'email' => 'required|email|max:254',
            'password' => 'required|string|min:12|max:72',
            'workspace' => 'required|string|max:100',
        ])->validate();

        if (strlen($password) > 72) {
            throw ValidationException::withMessages(['password' => 'Password must not exceed 72 bytes.']);
        }

        return DB::transaction(function () use ($name, $email, $password, $workspace): User {
            $state = DB::table('installation_state')->where('id', 1)->lockForUpdate()->first();
            if (! $state || $state->initialized_at !== null || User::query()->exists()) {
                throw ValidationException::withMessages(['installation' => 'Owner setup has already been completed.']);
            }
            $user = User::create(['name' => $name, 'email' => strtolower($email), 'password' => $password]);
            $space = Workspace::create(['name' => $workspace]);
            DB::table('memberships')->insert(['workspace_id' => $space->id, 'user_id' => $user->id, 'role' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('installation_state')->where('id', 1)->update(['initialized_at' => now()]);
            $this->audit->record($space->id, $user->id, 'installation.initialized');

            return $user;
        }, 3);
    }
}
