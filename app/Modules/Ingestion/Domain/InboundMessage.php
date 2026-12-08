<?php

namespace App\Modules\Ingestion\Domain;

use Illuminate\Validation\ValidationException;

final class InboundMessage
{
    public const CHANNELS = ['email', 'telegram', 'bale', 'sms'];

    public static function decode(string $channel, string $raw): array
    {
        abort_if(strlen($raw) > CanonicalEvent::MAX_BYTES, 413);
        try {
            $input = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ValidationException::withMessages(['message' => 'Invalid JSON.']);
        }
        if (! is_array($input) || array_is_list($input) || array_diff(array_keys($input), ['schema_version', 'message_id', 'sender', 'recipient', 'subject', 'body', 'occurred_at', 'conversation_id'])) {
            throw ValidationException::withMessages(['message' => 'Invalid inbound message envelope.']);
        }
        validator($input, [
            'schema_version' => 'required|string|in:1.0',
            'message_id' => 'required|string|max:160',
            'sender' => 'required|string|max:255',
            'recipient' => 'required|string|max:255',
            'subject' => 'nullable|string|max:255',
            'body' => 'required|string|max:8192',
            'occurred_at' => 'required|string|max:40',
            'conversation_id' => 'nullable|string|max:255',
        ])->validate();
        $id = $channel.':'.$input['message_id'];
        $event = [
            'schema_version' => '1.0', 'event_id' => $id,
            'external_alert_id' => $id, 'type' => 'message.'.$channel,
            'title' => ($input['subject'] ?? null) ?: ucfirst($channel).' message',
            'message' => $input['body'], 'severity' => 'info', 'status' => 'firing',
            'occurred_at' => $input['occurred_at'],
            'labels' => (object) ['channel' => $channel],
            'metadata' => (object) ['sender' => $input['sender'], 'recipient' => $input['recipient'], 'conversation_id' => $input['conversation_id'] ?? null],
        ];

        return CanonicalEvent::decode(CanonicalEvent::stableJson($event));
    }
}
