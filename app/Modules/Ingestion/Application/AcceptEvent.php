<?php

namespace App\Modules\Ingestion\Application;

use App\Modules\Adapters\Application\Adapters;
use App\Modules\Ingestion\Domain\CanonicalEvent;
use App\Modules\Ingestion\Domain\InboundMessage;
use App\Modules\Ingestion\Domain\TelegramUpdate;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AcceptEvent
{
    public function __construct(private Adapters $adapters) {}

    public function execute(string $sourceId, string $transport, ?string $token, string $raw): array
    {
        abort_unless(is_string($token) && preg_match('/^als_[a-f0-9]{64}$/D', $token), 401);
        abort_unless(in_array($transport, array_merge(['native', 'webhook'], InboundMessage::CHANNELS), true), 401);
        abort_if(strlen($raw) > CanonicalEvent::MAX_BYTES, 413);

        return DB::transaction(function () use ($sourceId, $transport, $token, $raw): array {
            $source = DB::table('sources')->where('id', $sourceId)->lockForUpdate()->first();
            abort_unless($source && $source->enabled && $source->transport === $transport && hash_equals($source->token_hash, hash('sha256', $token)), 401);
            [$data, $revision] = $this->adapters->normalize($source->workspace_id, $source->id, $transport, $raw);

            return $this->persist($source, $raw, $data, $revision);
        }, 3);
    }

    public function acceptTelegram(string $sourceId, ?string $token, string $raw): array
    {
        abort_unless(is_string($token) && preg_match('/^als_[a-f0-9]{64}$/D', $token), 401);
        abort_if(strlen($raw) > CanonicalEvent::MAX_BYTES, 413);

        return DB::transaction(function () use ($sourceId, $token, $raw): array {
            $source = DB::table('sources')->where('id', $sourceId)->lockForUpdate()->first();
            abort_unless($source && $source->enabled && $source->transport === 'telegram' && hash_equals($source->token_hash, hash('sha256', $token)), 401);
            $envelope = TelegramUpdate::envelope($raw);
            if ($envelope === null) {
                return ['ignored' => true];
            }
            [$data, $revision] = $this->adapters->normalize($source->workspace_id, $source->id, 'telegram', $envelope);

            return $this->persist($source, $raw, $data, $revision);
        }, 3);
    }

    /** Internal entrypoint only. The scheduler calls it inside its durable occurrence transaction. */
    public function acceptScheduled(string $workspace, string $sourceId, string $raw): array
    {
        return DB::transaction(function () use ($workspace, $sourceId, $raw): array {
            $source = DB::table('sources')->where('workspace_id', $workspace)->where('id', $sourceId)->lockForUpdate()->first();
            abort_unless($source && $source->enabled && $source->transport === 'schedule', 403);

            return $this->persist($source, $raw, CanonicalEvent::decode($raw), 'schedule:1.0');
        }, 3);
    }

    /** Internal entrypoint; only ManualEvents calls this after workspace authorization. */
    public function acceptManual(string $workspace, string $sourceId, string $raw): array
    {
        return DB::transaction(function () use ($workspace, $sourceId, $raw): array {
            $source = DB::table('sources')->where('workspace_id', $workspace)->where('id', $sourceId)->lockForUpdate()->first();
            abort_unless($source && $source->enabled && $source->transport === 'manual', 404);

            return $this->persist($source, $raw, CanonicalEvent::decode($raw), 'manual:1.0');
        }, 3);
    }

    private function persist(object $source, string $raw, array $data, string $revision): array
    {
        $canonical = CanonicalEvent::stableJson($data);
        $hash = hash('sha256', $canonical);
        $key = hash('sha256', $data['event_id']);
        $existing = DB::table('ingress_events')->where('workspace_id', $source->workspace_id)->where('source_id', $source->id)->where('event_key', $key)->first();
        if ($existing) {
            abort_unless(hash_equals($existing->payload_hash, $hash), 409, 'Event ID already used with different content.');

            return ['id' => $existing->id, 'duplicate' => true, 'state' => $existing->state];
        }
        $id = (string) Str::ulid();
        DB::table('ingress_events')->insert([
            'id' => $id, 'workspace_id' => $source->workspace_id, 'source_id' => $source->id, 'external_event_id' => $data['event_id'],
            'event_key' => $key, 'payload_hash' => $hash, 'raw_encrypted' => Crypt::encryptString($raw), 'canonical' => $canonical,
            'adapter_revision' => $revision, 'state' => 'accepted', 'received_at' => now(),
        ]);
        DB::table('outbox_messages')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $source->workspace_id, 'event_id' => $id, 'kind' => 'ingress.normalize', 'available_at' => now()]);

        return ['id' => $id, 'duplicate' => false, 'state' => 'accepted'];
    }
}
