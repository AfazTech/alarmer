<?php

namespace App\Modules\Ingestion\Domain;

use Illuminate\Validation\ValidationException;

final class TelegramUpdate
{
    /** Unsupported update types are acknowledged without generating an alert. */
    public static function envelope(string $raw): ?string
    {
        abort_if(strlen($raw) > CanonicalEvent::MAX_BYTES, 413);
        try {
            $update = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ValidationException::withMessages(['update' => 'Invalid JSON.']);
        }
        if (! is_array($update) || ! is_int($update['update_id'] ?? null) || $update['update_id'] < 0) {
            throw ValidationException::withMessages(['update' => 'Invalid update ID.']);
        }
        $message = $update['message'] ?? $update['channel_post'] ?? null;
        if ($message === null) {
            return null;
        }
        if (! is_array($message) || ! is_array($message['chat'] ?? null) || ! is_int($message['chat']['id'] ?? null) || ! is_int($message['date'] ?? null) || $message['date'] < 0 || $message['date'] > 4102444800) {
            throw ValidationException::withMessages(['update' => 'Invalid message fields.']);
        }
        $body = $message['text'] ?? $message['caption'] ?? null;
        if (! is_string($body) || trim($body) === '') {
            return null;
        }
        $sender = $message['sender_chat']['id'] ?? $message['from']['id'] ?? null;
        if (! is_int($sender)) {
            return null;
        }
        $chat = (string) $message['chat']['id'];

        return CanonicalEvent::stableJson([
            'schema_version' => '1.0', 'message_id' => (string) $update['update_id'],
            'sender' => (string) $sender, 'recipient' => $chat, 'conversation_id' => $chat,
            'body' => $body, 'occurred_at' => gmdate('Y-m-d\TH:i:s\Z', $message['date']),
        ]);
    }
}
