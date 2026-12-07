<?php

namespace App\Modules\Ingestion\Application;

use App\Modules\Adapters\Application\Adapters;
use App\Modules\Ingestion\Domain\CanonicalEvent;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AcceptEvent
{
    public function __construct(private Adapters $adapters) {}

    public function execute(string $sourceId, string $transport, ?string $token, string $raw): array
    {
        abort_unless(is_string($token) && preg_match('/^als_[a-f0-9]{64}$/D', $token), 401);
        abort_if(strlen($raw) > CanonicalEvent::MAX_BYTES, 413);

        return DB::transaction(function () use ($sourceId, $transport, $token, $raw): array {
            $source = DB::table('sources')->where('id', $sourceId)->lockForUpdate()->first();
            abort_unless($source && $source->enabled && $source->transport === $transport && hash_equals($source->token_hash, hash('sha256', $token)), 401);
            $sourceId = $source->id;
            [$data, $revision] = $this->adapters->normalize($source->workspace_id, $sourceId, $transport, $raw);
            $canonical = CanonicalEvent::stableJson($data);
            $hash = hash('sha256', $canonical);
            $key = hash('sha256', $data['event_id']);
            $existing = DB::table('ingress_events')->where('workspace_id', $source->workspace_id)->where('source_id', $sourceId)->where('event_key', $key)->first();
            if ($existing) {
                abort_unless(hash_equals($existing->payload_hash, $hash), 409, 'Event ID already used with different content.');

                return ['id' => $existing->id, 'duplicate' => true, 'state' => $existing->state];
            }
            $id = (string) Str::ulid();
            DB::table('ingress_events')->insert([
                'id' => $id, 'workspace_id' => $source->workspace_id, 'source_id' => $sourceId, 'external_event_id' => $data['event_id'],
                'event_key' => $key, 'payload_hash' => $hash, 'raw_encrypted' => Crypt::encryptString($raw), 'canonical' => $canonical,
                'adapter_revision' => $revision, 'state' => 'accepted', 'received_at' => now(),
            ]);
            DB::table('outbox_messages')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $source->workspace_id, 'event_id' => $id, 'kind' => 'ingress.normalize', 'available_at' => now()]);

            return ['id' => $id, 'duplicate' => false, 'state' => 'accepted'];
        }, 3);
    }
}
