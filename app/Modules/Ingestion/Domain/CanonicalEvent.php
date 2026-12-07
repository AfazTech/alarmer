<?php

namespace App\Modules\Ingestion\Domain;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Validation\ValidationException;
use JsonException;
use stdClass;

final class CanonicalEvent
{
    public const MAX_BYTES = 65536;

    public static function decode(string $raw): array
    {
        abort_if(strlen($raw) > self::MAX_BYTES, 413);
        try {
            $object = json_decode($raw, false, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ValidationException::withMessages(['event' => 'Invalid JSON or nesting.']);
        }
        if (! $object instanceof stdClass) {
            throw ValidationException::withMessages(['event' => 'JSON object required.']);
        }
        $data = get_object_vars($object);
        $allowed = ['schema_version', 'event_id', 'external_alert_id', 'type', 'title', 'message', 'severity', 'status', 'resource', 'occurred_at', 'labels', 'metadata'];
        if (array_diff(array_keys($data), $allowed)) {
            throw ValidationException::withMessages(['event' => 'Unknown event fields.']);
        }
        foreach (['labels', 'metadata'] as $map) {
            if (array_key_exists($map, $data) && ! $data[$map] instanceof stdClass) {
                throw ValidationException::withMessages([$map => 'JSON object required.']);
            }
            $data[$map] ??= new stdClass;
        }
        if (count((array) $data['labels']) > 64) {
            throw ValidationException::withMessages(['labels' => 'Too many labels.']);
        }
        foreach ((array) $data['labels'] as $key => $value) {
            if (! preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', (string) $key) || ! is_string($value) || mb_strlen($value) > 512) {
                throw ValidationException::withMessages(['labels' => 'Invalid label.']);
            }
        }
        $data['severity'] ??= 'unknown';
        validator($data, [
            'schema_version' => 'required|string|in:1.0',
            'event_id' => 'required|string|max:200',
            'external_alert_id' => 'sometimes|required|string|max:200',
            'type' => 'required|string|max:100|regex:/^[A-Za-z0-9_.:-]+$/D',
            'title' => 'required|string|max:255',
            'message' => 'sometimes|string|max:8192',
            'severity' => 'required|string|in:unknown,info,warning,error,critical',
            'status' => 'required|string|in:firing,recovery',
            'resource' => 'sometimes|string|max:255',
            'occurred_at' => 'required|string|max:40',
        ])->validate();
        $date = $data['occurred_at'];
        if (! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/D', $date)) {
            throw ValidationException::withMessages(['occurred_at' => 'RFC3339 timestamp required.']);
        }
        try {
            $instant = new DateTimeImmutable($date);
            $errors = DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) {
                throw new \RuntimeException('Invalid date');
            }
        } catch (\Exception) {
            throw ValidationException::withMessages(['occurred_at' => 'Invalid timestamp.']);
        }
        $data['occurred_at'] = $instant->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
        self::bound($data['metadata'], 0);

        return $data;
    }

    private static function bound(mixed $value, int $depth): void
    {
        if ($depth > 8 || ((is_array($value) || $value instanceof stdClass) && count((array) $value) > 128) || (is_float($value) && ! is_finite($value))) {
            throw ValidationException::withMessages(['metadata' => 'Metadata exceeds structural limits.']);
        }
        if (is_object($value) || is_array($value)) {
            foreach ((array) $value as $key => $child) {
                if (strlen((string) $key) > 128) {
                    throw ValidationException::withMessages(['metadata' => 'Metadata key too long.']);
                }
                self::bound($child, $depth + 1);
            }
        }
    }

    public static function stableJson(mixed $value): string
    {
        $sort = function (mixed $item) use (&$sort): mixed {
            if ($item instanceof stdClass) {
                $values = get_object_vars($item);
                ksort($values, SORT_STRING);

                return (object) array_map($sort, $values);
            }
            if (is_array($item)) {
                if (! array_is_list($item)) {
                    ksort($item, SORT_STRING);
                }

                return array_map($sort, $item);
            }

            return $item;
        };

        return json_encode($sort($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}
