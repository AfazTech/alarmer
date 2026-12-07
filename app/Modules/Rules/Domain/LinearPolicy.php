<?php

namespace App\Modules\Rules\Domain;

use Illuminate\Validation\ValidationException;

final class LinearPolicy
{
    private const MAX_DELAY = 604800;

    /** Compile a bounded, single-path graph into immutable logical sends relative to alert opening. */
    public static function compile(array $definition): array
    {
        $nodes = $definition['nodes'] ?? [];
        if (! is_array($nodes) || ! array_is_list($nodes) || count($nodes) < 2 || count($nodes) > 24) {
            self::invalid('Expected 2 to 24 nodes.');
        }
        $map = [];
        foreach ($nodes as $node) {
            if (! is_array($node) || ! is_string($node['id'] ?? null) || ! preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,47}$/D', $node['id']) || isset($map[$node['id']])) {
                self::invalid('Invalid or duplicate node ID.');
            }
            $map[$node['id']] = $node;
        }
        $id = $definition['entry'] ?? null;
        $visited = [];
        $steps = [];
        $offset = 0;
        while (true) {
            if (! is_string($id) || ! isset($map[$id]) || isset($visited[$id])) {
                self::invalid('Unknown edge or cycle.');
            }
            $visited[$id] = true;
            $node = $map[$id];
            $kind = $node['kind'] ?? null;
            if ($kind === 'finish') {
                self::fields($node, ['id', 'kind']);
                break;
            }
            if ($kind === 'delay') {
                self::fields($node, ['id', 'kind', 'seconds', 'next']);
                $offset += self::integer($node['seconds'] ?? null, 1, self::MAX_DELAY);
            } elseif ($kind === 'notification') {
                self::fields($node, ['id', 'kind', 'destinations', 'next', 'stop_on_ack', 'respect_silence', 'repeat', 'fallback']);
                $destinations = $node['destinations'] ?? null;
                if (! is_array($destinations) || ! array_is_list($destinations) || count($destinations) < 1 || count($destinations) > 10) {
                    self::invalid('Expected 1 to 10 destinations per notification.');
                }
                foreach ($destinations as $destination) {
                    if (! is_string($destination) || ! preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/Di', $destination)) {
                        self::invalid('Invalid destination ID.');
                    }
                }
                if (count(array_unique($destinations)) !== count($destinations)) {
                    self::invalid('Duplicate destination.');
                }
                foreach (['stop_on_ack', 'respect_silence'] as $flag) {
                    if (array_key_exists($flag, $node) && ! is_bool($node[$flag])) {
                        self::invalid('Policy flags must be booleans.');
                    }
                }
                $fallback = $node['fallback'] ?? null;
                if ($fallback !== null && (! is_string($fallback) || ! preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $fallback) || in_array($fallback, $destinations, true))) {
                    self::invalid('Fallback must be a distinct destination.');
                }
                $count = 1;
                $interval = 0;
                if (array_key_exists('repeat', $node)) {
                    $repeat = $node['repeat'];
                    if (! is_array($repeat)) {
                        self::invalid('Invalid repeat.');
                    }
                    self::fields($repeat, ['count', 'interval_seconds']);
                    $count = self::integer($repeat['count'] ?? null, 2, 20);
                    $interval = self::integer($repeat['interval_seconds'] ?? null, 10, self::MAX_DELAY);
                }
                for ($i = 0; $i < $count; $i++) {
                    foreach ($destinations as $destination) {
                        $steps[] = ['key' => $id.':'.$i, 'destination' => $destination, 'fallback' => $fallback, 'offset' => $offset + $i * $interval, 'stop_on_ack' => $node['stop_on_ack'] ?? false, 'respect_silence' => $node['respect_silence'] ?? true];
                        if (count($steps) > 100) {
                            self::invalid('At most 100 logical sends per alert.');
                        }
                    }
                }
                $offset += ($count - 1) * $interval;
            } else {
                self::invalid('Unsupported node kind.');
            }
            if ($offset > self::MAX_DELAY) {
                self::invalid('Policy duration exceeds seven days.');
            }
            $id = $node['next'] ?? null;
        }
        if (count($visited) !== count($map) || $steps === []) {
            self::invalid('All nodes must be reachable and at least one notification is required.');
        }

        return $steps;
    }

    public static function actions(array $definition): array
    {
        $actions = $definition['actions'] ?? [];
        if (! is_array($actions)) {
            self::invalid('Invalid actions.');
        }
        self::fields($actions, ['acknowledge', 'silence']);
        $result = [];
        foreach (['acknowledge', 'silence'] as $action) {
            $roles = $actions[$action] ?? [];
            if (! is_array($roles) || ! array_is_list($roles) || count($roles) > 3) {
                self::invalid('Invalid action roles.');
            }
            foreach ($roles as $role) {
                if (! in_array($role, ['owner', 'admin', 'operator'], true)) {
                    self::invalid('Unsupported action role.');
                }
            }
            if (count(array_unique($roles)) !== count($roles)) {
                self::invalid('Duplicate action role.');
            }
            $result[$action] = $roles;
        }

        return $result;
    }

    private static function fields(array $node, array $allowed): void
    {
        if (array_diff(array_keys($node), $allowed)) {
            self::invalid('Unexpected graph field.');
        }
    }

    private static function integer(mixed $value, int $min, int $max): int
    {
        if (! is_int($value) || $value < $min || $value > $max) {
            self::invalid('Invalid integer or timing bound.');
        }

        return $value;
    }

    private static function invalid(string $message): never
    {
        throw ValidationException::withMessages(['definition' => $message]);
    }
}
