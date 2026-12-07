<?php

namespace App\Modules\Adapters\Domain;

use App\Modules\Ingestion\Domain\CanonicalEvent;
use Illuminate\Validation\ValidationException;
use JsonException;
use stdClass;

final class Mapping
{
    private const FIELDS = ['event_id', 'external_alert_id', 'type', 'title', 'message', 'severity', 'status', 'resource', 'occurred_at', 'labels', 'metadata'];

    private const PATH = '/^\$(?:\.[A-Za-z_][A-Za-z0-9_-]*|\[(?:0|[1-9]\d{0,3})\]){1,12}$/D';

    public static function object(string $json, string $field): stdClass
    {
        if (strlen($json) > CanonicalEvent::MAX_BYTES) {
            self::fail($field, 'JSON exceeds 64 KiB.');
        }
        try {
            $value = json_decode($json, false, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            self::fail($field, 'Invalid JSON or excessive nesting.');
        }
        if (! $value instanceof stdClass) {
            self::fail($field, 'JSON object required.');
        }

        self::finite($value, $field);

        return $value;
    }

    private static function finite(mixed $value, string $field): void
    {
        if (is_float($value) && ! is_finite($value)) {
            self::fail($field, 'Non-finite JSON number.');
        }
        if (is_array($value) || $value instanceof stdClass) {
            foreach ((array) $value as $child) {
                self::finite($child, $field);
            }
        }
    }

    public static function definition(string $json): stdClass
    {
        $definition = self::object($json, 'definition');
        if (array_diff(array_keys((array) $definition), ['version', 'fields']) || ($definition->version ?? null) !== 1 || ! ($definition->fields ?? null) instanceof stdClass) {
            self::fail('definition', 'Expected version 1 and a fields object.');
        }
        $fields = (array) $definition->fields;
        if (array_diff(array_keys($fields), self::FIELDS) || array_diff(['event_id', 'type', 'title', 'status', 'occurred_at'], array_keys($fields))) {
            self::fail('definition', 'Missing required canonical field or unknown field.');
        }
        foreach ($fields as $field => $spec) {
            if (! $spec instanceof stdClass || array_diff(array_keys((array) $spec), ['path', 'constant', 'default', 'convert', 'values', 'regex'])) {
                self::fail($field, 'Invalid field mapping.');
            }
            $path = property_exists($spec, 'path');
            $constant = property_exists($spec, 'constant');
            if ($path === $constant || ($path && (! is_string($spec->path) || ! preg_match(self::PATH, $spec->path))) || ($constant && property_exists($spec, 'default'))) {
                self::fail($field, 'Specify exactly one valid path or constant; default is for paths.');
            }
            if (property_exists($spec, 'convert') && ! in_array($spec->convert, ['string', 'integer', 'boolean', 'unix_seconds'], true)) {
                self::fail($field, 'Unsupported conversion.');
            }
            if (property_exists($spec, 'values')) {
                if (! is_array($spec->values) || count($spec->values) > 32 || ! count($spec->values)) {
                    self::fail($field, 'Value map must contain 1 to 32 entries.');
                }
                $seen = [];
                foreach ($spec->values as $entry) {
                    if (! $entry instanceof stdClass || count((array) $entry) !== 2 || ! property_exists($entry, 'from') || ! property_exists($entry, 'to') || ! is_scalar($entry->from) || ! is_scalar($entry->to) || in_array($entry->from, $seen, true)) {
                        self::fail($field, 'Invalid or duplicate typed value-map entry.');
                    }
                    $seen[] = $entry->from;
                }
            }
            if (property_exists($spec, 'regex')) {
                self::pattern($spec->regex, $field);
            }
        }

        return $definition;
    }

    public static function apply(string $definition, string $raw): array
    {
        $spec = self::definition($definition);
        $input = self::object($raw, 'payload');
        $output = ['schema_version' => '1.0'];
        foreach ($spec->fields as $field => $rule) {
            if (property_exists($rule, 'constant')) {
                $value = $rule->constant;
            } else {
                [$found, $value] = self::extract($input, $rule->path);
                if (! $found) {
                    if (! property_exists($rule, 'default')) {
                        continue;
                    }
                    $value = $rule->default;
                }
            }
            if (property_exists($rule, 'regex')) {
                if (! is_string($value) || strlen($value) > 2048 || @preg_match(self::pattern($rule->regex, $field), $value, $matches) !== 1) {
                    self::fail($field, 'Regex did not match or exceeded its limits.');
                }
                $value = $matches[1] ?? $matches[0];
            }
            if (property_exists($rule, 'convert')) {
                $value = self::convert($value, $rule->convert, $field);
            }
            if (property_exists($rule, 'values')) {
                $matched = false;
                foreach ($rule->values as $entry) {
                    if ($value === $entry->from) {
                        $value = $entry->to;
                        $matched = true;
                        break;
                    }
                }
                if (! $matched) {
                    self::fail($field, 'No matching value-map entry.');
                }
            }
            $output[$field] = $value;
        }

        return CanonicalEvent::decode(CanonicalEvent::stableJson($output));
    }

    private static function extract(stdClass $input, string $path): array
    {
        preg_match_all('/\.([A-Za-z_][A-Za-z0-9_-]*)|\[(\d+)\]/', $path, $parts, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $value = $input;
        foreach ($parts as $part) {
            if ($part[1] !== null && $value instanceof stdClass && property_exists($value, $part[1])) {
                $value = $value->{$part[1]};
            } elseif ($part[2] !== null && is_array($value) && array_key_exists((int) $part[2], $value)) {
                $value = $value[(int) $part[2]];
            } else {
                return [false, null];
            }
        }

        return [true, $value];
    }

    private static function convert(mixed $value, string $type, string $field): mixed
    {
        if ($type === 'string' && (is_string($value) || is_int($value) || is_bool($value) || (is_float($value) && is_finite($value)))) {
            return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }
        if ($type === 'boolean' && in_array($value, [true, false, 0, 1, '0', '1', 'true', 'false'], true)) {
            return in_array($value, [true, 1, '1', 'true'], true);
        }
        if (in_array($type, ['integer', 'unix_seconds'], true) && (is_int($value) || (is_string($value) && preg_match('/^-?(0|[1-9]\d{0,18})$/D', $value)))) {
            $integer = filter_var($value, FILTER_VALIDATE_INT);
            if ($integer !== false) {
                if ($type === 'integer') {
                    return $integer;
                }
                if ($integer >= 0 && $integer <= 253402300799) {
                    return gmdate('Y-m-d\TH:i:s\Z', $integer);
                }
            }
        }
        self::fail($field, 'Value cannot be converted to '.$type.'.');
    }

    private static function pattern(mixed $regex, string $field): string
    {
        if (! is_string($regex) || strlen($regex) > 128 || $regex === '' || str_contains($regex, '~') || str_contains($regex, '(?') || str_contains($regex, '(*')) {
            self::fail($field, 'Unsupported regex syntax.');
        }
        $pattern = '~(*NO_JIT)(*LIMIT_MATCH=10000)(*LIMIT_DEPTH=100)'.$regex.'~u';
        if (@preg_match($pattern, '') === false) {
            self::fail($field, 'Invalid regex.');
        }

        return $pattern;
    }

    private static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
