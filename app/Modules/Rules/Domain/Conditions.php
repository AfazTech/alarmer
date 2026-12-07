<?php

namespace App\Modules\Rules\Domain;

use Illuminate\Validation\ValidationException;

final class Conditions
{
    private const PATH = '/^(?:type|title|message|severity|status|resource|external_alert_id|event_id|labels(?:\.[A-Za-z0-9_-]+){1,6}|metadata(?:\.[A-Za-z0-9_-]+){1,6})$/D';

    public static function validPath(mixed $path, bool $alert = false): bool
    {
        return is_string($path) && strlen($path) <= 128 && (preg_match(self::PATH, $path) === 1 || ($alert && in_array($path, ['alert.acknowledged', 'alert.silenced', 'alert.state', 'alert.severity', 'alert.occurrences'], true)));
    }

    public static function validate(mixed $node, int $depth = 0, bool $alert = false): void
    {
        if ($depth > 6 || ! is_array($node) || ! is_string($node['op'] ?? null)) {
            self::invalid();
        }
        $op = $node['op'];
        if (in_array($op, ['and', 'or', 'not'], true)) {
            $args = $node['args'] ?? null;
            if (array_diff(array_keys($node), ['op', 'args']) || ! is_array($args) || ! array_is_list($args) || count($args) < 1 || count($args) > 8 || ($op === 'not' && count($args) !== 1)) {
                self::invalid();
            }
            foreach ($args as $child) {
                self::validate($child, $depth + 1, $alert);
            }

            return;
        }
        if (! self::validPath($node['path'] ?? null, $alert) || array_diff(array_keys($node), ['op', 'path', 'value'])) {
            self::invalid();
        }
        if ($op === 'exists' && ! array_key_exists('value', $node)) {
            return;
        }
        if (! in_array($op, ['eq', 'ne', 'gt', 'gte', 'lt', 'lte', 'contains'], true) || ! array_key_exists('value', $node) || ! is_scalar($node['value']) || (is_float($node['value']) && ! is_finite($node['value'])) || (is_string($node['value']) && strlen($node['value']) > 1024)) {
            self::invalid();
        }
        if ($op === 'contains' && ! is_string($node['value'])) {
            self::invalid();
        }
        if (in_array($op, ['gt', 'gte', 'lt', 'lte'], true) && ! is_int($node['value']) && ! is_float($node['value'])) {
            self::invalid();
        }
    }

    public static function value(array $event, string $path): mixed
    {
        $current = $event;
        foreach (explode('.', $path) as $part) {
            if (! is_array($current) || ! array_key_exists($part, $current)) {
                return null;
            }
            $current = $current[$part];
        }

        return $current;
    }

    public static function matches(array $node, array $event): bool
    {
        $op = $node['op'];
        if ($op === 'and' || $op === 'or') {
            foreach ($node['args'] as $arg) {
                if (self::matches($arg, $event) === ($op === 'or')) {
                    return $op === 'or';
                }
            }

            return $op === 'and';
        }
        if ($op === 'not') {
            return ! self::matches($node['args'][0], $event);
        }
        $left = self::value($event, $node['path']);
        if ($op === 'exists') {
            return $left !== null;
        }
        if (! is_scalar($left)) {
            return false;
        }
        $right = $node['value'];
        $numeric = (is_int($left) || is_float($left)) && (is_int($right) || is_float($right));

        return match ($op) {
            'eq' => $left === $right,
            'ne' => $left !== $right,
            'gt' => $numeric && $left > $right,
            'gte' => $numeric && $left >= $right,
            'lt' => $numeric && $left < $right,
            'lte' => $numeric && $left <= $right,
            'contains' => is_string($left) && str_contains($left, $right),
            default => false,
        };
    }

    private static function invalid(): never
    {
        throw ValidationException::withMessages(['definition' => 'Invalid or excessively nested typed condition.']);
    }
}
