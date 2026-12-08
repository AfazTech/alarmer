<?php

namespace App\Modules\Delivery\Application;

use App\Contracts\WorkspaceAuthorization;
use App\Models\User;
use App\Modules\Identity\Application\Audit;
use App\Modules\Identity\Domain\MembershipRole;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ProviderInstances
{
    public const CHANNELS = ['telegram', 'bale', 'sms', 'call', 'push'];

    public function __construct(private WorkspaceAuthorization $access, private Audit $audit, private ChannelRegistry $channels) {}

    public function authorize(User $actor, string $workspace): void
    {
        abort_unless($this->access->allows($actor, $workspace, MembershipRole::Owner, MembershipRole::Admin), 403);
    }

    public function create(User $actor, string $workspace, array $input): string
    {
        $this->authorize($actor, $workspace);
        validator($input, ['name' => 'required|string|max:100', 'channel' => 'required|in:'.implode(',', self::CHANNELS), 'interval_seconds' => 'required|integer|min:1|max:3600'])->validate();
        $config = $this->credentials($input['channel'], $input);

        return DB::transaction(function () use ($actor, $workspace, $input, $config): string {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $this->authorize($actor, $workspace);
            $id = (string) Str::ulid();
            DB::table('provider_instances')->insert(['id' => $id, 'workspace_id' => $workspace, 'name' => $input['name'], 'channel' => $input['channel'], 'configuration' => self::encrypt($config), 'interval_seconds' => (int) $input['interval_seconds'], 'created_at' => now(), 'updated_at' => now()]);
            $this->audit->record($workspace, $actor->id, 'provider.created', ['provider_id' => $id]);

            return $id;
        }, 3);
    }

    public function rotate(User $actor, string $workspace, string $id, array $input): void
    {
        DB::transaction(function () use ($actor, $workspace, $id, $input): void {
            $row = $this->locked($actor, $workspace, $id);
            $config = $this->credentials($row->channel, $input);
            DB::table('provider_instances')->where('workspace_id', $workspace)->where('id', $row->id)->update(['configuration' => self::encrypt($config), 'revision' => $row->revision + 1, 'updated_at' => now()]);
            $this->audit->record($workspace, $actor->id, 'provider.rotated', ['provider_id' => $id, 'revision' => $row->revision + 1]);
        }, 3);
    }

    public function toggle(User $actor, string $workspace, string $id): void
    {
        DB::transaction(function () use ($actor, $workspace, $id): void {
            $row = $this->locked($actor, $workspace, $id);
            DB::table('provider_instances')->where('workspace_id', $workspace)->where('id', $row->id)->update(['enabled' => ! $row->enabled, 'updated_at' => now()]);
            $this->audit->record($workspace, $actor->id, 'provider.toggled', ['provider_id' => $id, 'enabled' => ! $row->enabled]);
        }, 3);
    }

    public function configure(User $actor, string $workspace, string $id, array $input): void
    {
        validator($input, ['name' => 'required|string|max:100', 'interval_seconds' => 'required|integer|min:1|max:3600'])->validate();
        DB::transaction(function () use ($actor, $workspace, $id, $input): void {
            $row = $this->locked($actor, $workspace, $id);
            DB::table('provider_instances')->where('workspace_id', $workspace)->where('id', $row->id)->update(['name' => $input['name'], 'interval_seconds' => (int) $input['interval_seconds'], 'updated_at' => now()]);
            $this->audit->record($workspace, $actor->id, 'provider.configured', ['provider_id' => $id]);
        }, 3);
    }

    private function locked(User $actor, string $workspace, string $id): object
    {
        DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
        $this->authorize($actor, $workspace);
        $row = DB::table('provider_instances')->where('workspace_id', $workspace)->where('id', $id)->lockForUpdate()->first();
        abort_unless($row, 404);

        return $row;
    }

    private function credentials(string $channel, array $input): array
    {
        validator($input, ['token' => 'required|string|max:256', 'endpoint' => 'nullable|string|max:2048'])->validate();
        // Validate credentials through the same driver as the actual destination;
        // the synthetic target is used only for validation, never stored or sent.
        $target = match ($channel) {
            'telegram', 'bale' => '1',
            'sms', 'call' => '+12025550123',
            'push' => 'validation',
            default => throw new \LogicException('Unsupported shared provider.'),
        };
        $config = $this->channels->configuration($channel, ['target' => $target, 'token' => $input['token'], 'endpoint' => $input['endpoint'] ?? null]);
        unset($config['target']);

        return $config;
    }

    public static function decrypt(object $instance): array
    {
        return json_decode(Crypt::decryptString($instance->configuration), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function encrypt(array $config): string
    {
        return Crypt::encryptString(json_encode($config, JSON_THROW_ON_ERROR));
    }
}
