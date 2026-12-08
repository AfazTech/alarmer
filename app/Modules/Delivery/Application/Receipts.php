<?php

namespace App\Modules\Delivery\Application;

use App\Models\User;
use App\Modules\Alerts\Application\Timeline;
use App\Modules\Identity\Application\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Receipts
{
    public function __construct(private ProviderInstances $providers, private Timeline $timeline, private Audit $audit) {}

    public function rotate(User $actor, string $workspace, string $provider): string
    {
        return DB::transaction(function () use ($actor, $workspace, $provider): string {
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $this->providers->authorize($actor, $workspace);
            $row = DB::table('provider_instances')->where('workspace_id', $workspace)->where('id', $provider)->first();
            abort_unless($row && in_array($row->channel, ['sms', 'call', 'push'], true), 404);
            $token = 'alr_'.bin2hex(random_bytes(32));
            DB::table('provider_instances')->where('workspace_id', $workspace)->where('id', $row->id)->update(['receipt_token_hash' => hash('sha256', $token)]);
            $this->audit->record($workspace, $actor->id, 'provider.receipt_token_rotated', ['provider_id' => $row->id]);

            return $token;
        }, 3);
    }

    public function accept(string $provider, ?string $token, array $input): array
    {
        abort_unless(is_string($token) && preg_match('/^alr_[a-f0-9]{64}$/D', $token), 401);
        $instance = DB::table('provider_instances')->where('id', $provider)->first();
        abort_unless($instance && $instance->receipt_token_hash && hash_equals($instance->receipt_token_hash, hash('sha256', $token)), 401);
        $data = validator($input, [
            'event_id' => 'required|string|max:160', 'delivery_id' => 'required|string|max:80',
            'provider_id' => 'required|string|max:128', 'state' => 'required|in:delivered,failed',
        ])->validate();

        return DB::transaction(function () use ($instance, $token, $data): array {
            $workspace = $instance->workspace_id;
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
            $current = DB::table('provider_instances')->where('workspace_id', $workspace)->where('id', $instance->id)->first();
            abort_unless($current && $current->receipt_token_hash && hash_equals($current->receipt_token_hash, hash('sha256', $token)), 401);
            $key = hash('sha256', $data['event_id']);
            ksort($data);
            $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
            $previous = DB::table('provider_receipts')->where('workspace_id', $workspace)->where('provider_instance_id', $current->id)->where('event_key', $key)->first();
            if ($previous) {
                abort_unless(hash_equals($previous->payload_hash, $hash), 409);

                return ['duplicate' => true];
            }
            $attempts = DB::table('delivery_attempts as a')->join('deliveries as d', function ($join): void {
                $join->on('a.workspace_id', '=', 'd.workspace_id')->on('a.delivery_id', '=', 'd.id');
            })->where('a.workspace_id', $workspace)->where('a.provider_instance_id', $current->id)->where('a.state', 'accepted')->where('a.provider_id', $data['provider_id'])
                ->where(function ($query) use ($data): void {
                    $query->where('a.batch_key', $data['delivery_id'])->orWhere(function ($query) use ($data): void {
                        $query->whereNull('a.batch_key')->where('a.delivery_id', $data['delivery_id']);
                    });
                })->select('a.id', 'a.receipt_state', 'd.alert_id', 'a.delivery_id')->get();
            abort_if($attempts->isEmpty(), 409, 'Accepted delivery not yet available.');
            foreach ($attempts as $attempt) {
                abort_if($attempt->receipt_state !== null && $attempt->receipt_state !== $data['state'], 409, 'Conflicting terminal receipt.');
            }
            DB::table('provider_receipts')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $workspace, 'provider_instance_id' => $current->id, 'event_key' => $key, 'payload_hash' => $hash, 'created_at' => now()]);
            foreach ($attempts as $attempt) {
                if ($attempt->receipt_state === null) {
                    DB::table('delivery_attempts')->where('workspace_id', $workspace)->where('id', $attempt->id)->update(['receipt_state' => $data['state'], 'receipt_at' => now()]);
                    $this->timeline->record($workspace, $attempt->alert_id, 'delivery.receipt', details: ['delivery_id' => $attempt->delivery_id, 'state' => $data['state']]);
                }
            }

            return ['duplicate' => false];
        }, 3);
    }
}
