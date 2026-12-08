<?php

namespace App\Modules\Identity\Application;

use App\Contracts\WorkspaceAuthorization;
use App\Models\User;
use App\Modules\Identity\Domain\MembershipRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ApiKeys
{
    public const SCOPES = ['workspace:read', 'alerts:read', 'alerts:write', 'sources:read', 'sources:write', 'events:read', 'events:write', 'rules:read', 'rules:write', 'configuration:read', 'simulator:run', 'reports:read', 'simulator:live', 'configuration:write', 'keys:manage', 'members:manage', 'retention:write', 'reports:write'];

    public static function scopeRules(): array
    {
        return ['scopes' => 'required|array|min:1|max:'.count(self::SCOPES), 'scopes.*' => 'required|in:'.implode(',', self::SCOPES).'|distinct'];
    }

    public function __construct(private WorkspaceAuthorization $access, private Audit $audit) {}

    public function issue(User $user, string $workspace, string $name, int $days, array $scopes = ['workspace:read']): string
    {
        validator(['scopes' => $scopes], self::scopeRules())->validate();

        return DB::transaction(function () use ($user, $workspace, $name, $days, $scopes): string {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            abort_unless($this->access->allows($user, $workspace, MembershipRole::Owner, MembershipRole::Admin), 403);
            $id = (string) Str::ulid();
            $token = 'alm_'.bin2hex(random_bytes(32));
            DB::table('api_keys')->insert([
                'id' => $id, 'workspace_id' => $workspace, 'user_id' => $user->id,
                'name' => $name, 'token_hash' => hash('sha256', $token),
                'scopes' => json_encode(array_values($scopes), JSON_THROW_ON_ERROR),
                'expires_at' => now()->addDays($days), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record($workspace, $user->id, 'api_key.created', ['key_id' => $id]);

            return $token;
        });
    }

    public function revoke(User $user, string $workspace, string $id): void
    {
        DB::transaction(function () use ($user, $workspace, $id): void {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            abort_unless($this->access->allows($user, $workspace, MembershipRole::Owner, MembershipRole::Admin), 403);
            $key = DB::table('api_keys')->where('workspace_id', $workspace)->where('id', $id)->lockForUpdate()->first();
            abort_unless($key, 404);
            if ($key->revoked_at === null) {
                DB::table('api_keys')->where('workspace_id', $workspace)->where('id', $id)->update(['revoked_at' => now(), 'updated_at' => now()]);
                $this->audit->record($workspace, $user->id, 'api_key.revoked', ['key_id' => $id]);
            }
        });
    }

    public function authorize(?string $token, string $workspace, string $scope): User
    {
        abort_unless(is_string($token) && preg_match('/^alm_[a-f0-9]{64}$/D', $token), 401);
        $key = DB::table('api_keys')->where('token_hash', hash('sha256', $token))
            ->whereNull('revoked_at')->where('expires_at', '>', now())->first();
        abort_unless($key, 401);
        abort_unless($key->workspace_id === $workspace && in_array($scope, json_decode($key->scopes, true, flags: JSON_THROW_ON_ERROR), true), 403);
        $user = User::find($key->user_id);
        abort_unless($user && $this->access->allows($user, $workspace, MembershipRole::Owner, MembershipRole::Admin), 403);

        return $user;
    }
}
