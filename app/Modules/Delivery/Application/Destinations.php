<?php

namespace App\Modules\Delivery\Application;

use App\Contracts\WorkspaceAuthorization;
use App\Models\User;
use App\Modules\Identity\Application\Audit;
use App\Modules\Identity\Domain\MembershipRole;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Destinations
{
    public function __construct(private WorkspaceAuthorization $access, private Audit $audit, private ChannelRegistry $channels) {}

    public function create(User $actor, string $workspace, array $data): string
    {
        $this->authorize($actor, $workspace);
        validator($data, ['name' => 'required|string|max:100', 'channel' => 'required|string|max:16', 'target' => 'required|string|max:2048', 'token' => 'nullable|string|max:256', 'endpoint' => 'nullable|string|max:2048', 'provider_instance_id' => 'nullable|string|size:26', 'interval_seconds' => 'required|integer|min:1|max:3600'])->validate();

        return DB::transaction(function () use ($actor, $workspace, $data): string {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $this->authorize($actor, $workspace);
            $instance = null;
            if (! empty($data['provider_instance_id'])) {
                $instance = DB::table('provider_instances')->where('workspace_id', $workspace)->where('id', $data['provider_instance_id'])->where('channel', $data['channel'])->lockForUpdate()->first();
                abort_unless($instance && $instance->enabled, 422, 'Invalid or disabled provider instance.');
                $configuration = $this->channels->configuration($data['channel'], ProviderInstances::decrypt($instance) + ['target' => $data['target']]);
                $configuration = ['target' => $configuration['target']];
            } else {
                $configuration = $this->channels->configuration($data['channel'], $data);
            }
            $id = (string) Str::ulid();
            DB::table('destinations')->insert(['id' => $id, 'workspace_id' => $workspace, 'name' => $data['name'], 'channel' => $data['channel'], 'provider_instance_id' => $instance?->id, 'configuration' => Crypt::encryptString(json_encode($configuration, JSON_THROW_ON_ERROR)), 'interval_seconds' => (int) $data['interval_seconds'], 'created_at' => now(), 'updated_at' => now()]);
            $this->audit->record($workspace, $actor->id, 'destination.created', ['destination_id' => $id]);

            return $id;
        }, 3);
    }

    public function assign(User $actor, string $workspace, string $destination, string $provider): void
    {
        DB::transaction(function () use ($actor, $workspace, $destination, $provider): void {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $this->authorize($actor, $workspace);
            $row = DB::table('destinations')->where('workspace_id', $workspace)->where('id', $destination)->lockForUpdate()->first();
            abort_unless($row, 404);
            $instance = DB::table('provider_instances')->where('workspace_id', $workspace)->where('id', $provider)->where('channel', $row->channel)->where('enabled', true)->first();
            abort_unless($instance && ManagedProfiles::active($instance), 422, 'Invalid provider.');
            if ($row->provider_instance_id === $instance->id) {
                return;
            }
            $stored = json_decode(Crypt::decryptString($row->configuration), true, flags: JSON_THROW_ON_ERROR);
            $config = $this->channels->configuration($row->channel, ProviderInstances::decrypt($instance) + ['target' => $stored['target'] ?? '']);
            DB::table('destinations')->where('workspace_id', $workspace)->where('id', $row->id)->update(['provider_instance_id' => $instance->id, 'configuration' => Crypt::encryptString(json_encode(['target' => $config['target']], JSON_THROW_ON_ERROR)), 'verified_at' => null, 'verified_provider_revision' => null, 'updated_at' => now()]);
            DB::table('destination_probes')->where('workspace_id', $workspace)->where('destination_id', $row->id)->whereIn('state', ['queued', 'sending', 'accepted'])->update(['state' => 'superseded', 'challenge_encrypted' => null, 'simulation_encrypted' => null, 'challenge_hash' => null, 'lease_until' => null, 'updated_at' => now()]);
            $this->audit->record($workspace, $actor->id, 'destination.provider_assigned', ['destination_id' => $row->id, 'provider_id' => $instance->id]);
        }, 3);
    }

    public function toggle(User $actor, string $workspace, string $id): void
    {
        DB::transaction(function () use ($actor, $workspace, $id): void {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $this->authorize($actor, $workspace);
            $row = DB::table('destinations')->where('workspace_id', $workspace)->where('id', $id)->lockForUpdate()->first();
            abort_unless($row, 404);
            DB::table('destinations')->where('workspace_id', $workspace)->where('id', $row->id)->update(['enabled' => ! $row->enabled, 'updated_at' => now()]);
            $this->audit->record($workspace, $actor->id, 'destination.toggled', ['destination_id' => $row->id, 'enabled' => ! $row->enabled]);
        }, 3);
    }

    private function authorize(User $actor, string $workspace): void
    {
        abort_unless($this->access->allows($actor, $workspace, MembershipRole::Owner, MembershipRole::Admin), 403);
    }
}
