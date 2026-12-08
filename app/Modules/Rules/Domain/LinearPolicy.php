<?php

namespace App\Modules\Rules\Domain;

use Illuminate\Validation\ValidationException;

final class LinearPolicy
{
    private const MAX_DELAY = 604800;

    /** Validate and compile a bounded DAG; every possible path is represented. */
    public static function compile(array $definition): array
    {
        return self::plan($definition)['steps'];
    }

    public static function plan(array $definition): array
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
        $steps = [];
        $decisions = [];
        $reachable = [];
        $visits = 0;
        $walk = function (mixed $id, int $offset, array $guards, array $visited) use (&$walk, &$steps, &$decisions, &$reachable, &$visits, $map): void {
            if (++$visits > 256 || ! is_string($id) || ! isset($map[$id]) || isset($visited[$id]) || $offset > self::MAX_DELAY) {
                self::invalid('Invalid graph edge, cycle or execution bound.');
            }
            $visited[$id] = true;
            $reachable[$id] = true;
            $node = $map[$id];
            $kind = $node['kind'] ?? null;
            $suffix = $guards === [] ? '' : ':'.substr(hash('sha256', json_encode($guards, JSON_THROW_ON_ERROR)), 0, 24);
            if ($kind === 'finish') {
                self::fields($node, ['id', 'kind']);

                return;
            }
            if ($kind === 'condition') {
                self::fields($node, ['id', 'kind', 'expression', 'true', 'false']);
                Conditions::validate($node['expression'] ?? null, 0, true);
                $key = $id.$suffix;
                $decisions[] = ['key' => $key, 'offset' => $offset, 'guards' => $guards, 'expression' => $node['expression']];
                if (count($decisions) > 64) {
                    self::invalid('Too many decision occurrences.');
                }
                $walk($node['true'] ?? null, $offset, $guards + [$key => true], $visited);
                $walk($node['false'] ?? null, $offset, $guards + [$key => false], $visited);

                return;
            }
            if ($kind === 'delay') {
                self::fields($node, ['id', 'kind', 'seconds', 'next']);
                $offset += self::integer($node['seconds'] ?? null, 1, self::MAX_DELAY);
            } elseif ($kind === 'notification') {
                self::fields($node, ['id', 'kind', 'destinations', 'next', 'stop_on_ack', 'respect_silence', 'repeat', 'fallback', 'template', 'template_version_id', 'recipient', 'interactive']);
                $recipient = $node['recipient'] ?? null;
                if ($recipient !== null && (! is_array($recipient) || array_diff(array_keys($recipient), ['kind', 'id']) || ! in_array($recipient['kind'] ?? null, ['contact', 'group', 'rotation'], true) || ! is_string($recipient['id'] ?? null) || ! preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/Di', $recipient['id']) || isset($node['destinations']))) {
                    self::invalid('Choose destinations or one valid recipient reference.');
                }
                $destinations = $recipient === null ? ($node['destinations'] ?? null) : [null];
                if (! is_array($destinations) || ! array_is_list($destinations) || count($destinations) < 1 || count($destinations) > 10) {
                    self::invalid('Expected 1 to 10 destinations per notification.');
                }
                foreach ($destinations as $destination) {
                    if ($recipient === null && (! is_string($destination) || ! preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/Di', $destination))) {
                        self::invalid('Invalid destination ID.');
                    }
                }
                if ($recipient === null && count(array_unique(array_map('strtoupper', $destinations))) !== count($destinations)) {
                    self::invalid('Duplicate destination.');
                }
                foreach (['stop_on_ack', 'respect_silence', 'interactive'] as $flag) {
                    if (array_key_exists($flag, $node) && ! is_bool($node[$flag])) {
                        self::invalid('Policy flags must be booleans.');
                    }
                }
                $fallback = $node['fallback'] ?? null;
                if ($fallback !== null && (! is_string($fallback) || ! preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/Di', $fallback) || ($recipient !== null || in_array(strtoupper($fallback), array_map('strtoupper', $destinations), true)))) {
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
                if (isset($node['template'], $node['template_version_id'])) {
                    self::invalid('Choose inline template or library revision, not both.');
                }
                if (isset($node['template_version_id']) && (! is_string($node['template_version_id']) || ! preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/Di', $node['template_version_id']))) {
                    self::invalid('Invalid template revision.');
                }
                for ($i = 0; $i < $count; $i++) {
                    foreach ($destinations as $destination) {
                        $steps[] = ['key' => $id.':'.$i.$suffix, 'destination' => $destination, 'recipient' => $recipient, 'interactive' => $node['interactive'] ?? false, 'fallback' => $fallback, 'offset' => $offset + $i * $interval, 'stop_on_ack' => $node['stop_on_ack'] ?? false, 'respect_silence' => $node['respect_silence'] ?? true, 'guards' => $guards, 'template' => $node['template'] ?? null, 'template_version_id' => $node['template_version_id'] ?? null];
                        if (array_sum(array_map(fn ($step) => $step['recipient'] === null ? 1 : 10, $steps)) > 100) {
                            self::invalid('At most 100 candidate logical sends per alert.');
                        }
                    }
                }
                $offset += ($count - 1) * $interval;
            } else {
                self::invalid('Unsupported node kind.');
            }
            $walk($node['next'] ?? null, $offset, $guards, $visited);
        };
        $walk($definition['entry'] ?? null, 0, [], []);
        if (count($reachable) !== count($map) || $steps === []) {
            self::invalid('All nodes must be reachable and at least one notification is required.');
        }

        return compact('steps', 'decisions');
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
