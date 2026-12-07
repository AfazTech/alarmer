<?php

namespace App\Modules\Templates\Domain;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Validation\ValidationException;

final class Renderer
{
    public static function validate(mixed $definition): array
    {
        if (! is_array($definition) || $definition === [] || array_diff(array_keys($definition), ['telegram', 'email', 'webhook', 'bale', 'sms', 'call', 'push'])) {
            self::invalid('Expected channel template object.');
        }
        foreach ($definition as $channel => $value) {
            if ($channel === 'email') {
                if (! is_array($value) || array_diff(array_keys($value), ['subject', 'body']) || ! isset($value['subject'], $value['body'])) {
                    self::invalid('Email requires subject and body.');
                }
                self::parse($value['subject'], false);
                self::parse($value['body'], false);
            } else {
                self::parse($value, $channel === 'webhook');
            }
        }

        return $definition;
    }

    public static function render(array $definition, string $channel, array $context): ?array
    {
        self::validate($definition);
        if (! array_key_exists($channel, $definition)) {
            return null;
        }
        $value = $definition[$channel];
        if ($channel === 'email') {
            $subject = str_replace(["\r", "\n"], ' ', self::text($value['subject'], $context));
            $body = self::text($value['body'], $context);
            if ($subject === '' || mb_strlen($subject) > 200 || strlen($body) > 16384) {
                self::invalid('Email subject/body exceeds bounds.');
            }

            return compact('subject', 'body');
        }
        $body = self::text($value, $context, $channel === 'webhook');
        if (in_array($channel, ['telegram', 'bale', 'sms', 'call', 'push'], true)) {
            $limit = match ($channel) {
                'sms' => 1600, 'call', 'push' => 2000, default => 4000
            };
            if ($body === '' || mb_strlen($body) > $limit) {
                self::invalid('Text output exceeds channel bounds.');
            }

            return ['body' => $body];
        }
        try {
            $json = json_decode($body, false, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            self::invalid('Webhook rendered invalid JSON.');
        }
        if (! $json instanceof \stdClass || (array) $json === [] || strlen($body) > 16384) {
            self::invalid('Webhook requires a nonempty JSON object, up to 16 KiB.');
        }

        return ['json' => get_object_vars($json)];
    }

    private static function parse(mixed $source, bool $json): array
    {
        if (! is_string($source) || $source === '' || strlen($source) > 8192) {
            self::invalid('Template must contain 1\u20138192 bytes.');
        }
        $parts = preg_split('/(\{\{.*?\}\})/s', $source, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        if ($parts === false || count($parts) > 257) {
            self::invalid('Template token limit.');
        }
        $i = 0;
        [$nodes, $stop] = self::block($parts, $i, 0, $json);
        if ($stop !== null || $i !== count($parts)) {
            self::invalid('Unbalanced template block.');
        }

        return $nodes;
    }

    private static function block(array $parts, int &$i, int $depth, bool $json): array
    {
        if ($depth > 4) {
            self::invalid('Template nesting limit.');
        }
        $nodes = [];
        while ($i < count($parts)) {
            $part = $parts[$i++];
            if (! str_starts_with($part, '{{')) {
                if (str_contains($part, '{{')) {
                    self::invalid('Malformed template tag.');
                }
                $nodes[] = ['text', $part];

                continue;
            }
            if (! str_ends_with($part, '}}')) {
                self::invalid('Unclosed template tag.');
            }
            $tag = trim(substr($part, 2, -2));
            if (in_array($tag, ['else', '/if', '/each'], true)) {
                return [$nodes, $tag];
            }
            if (str_starts_with($tag, '#if ') || str_starts_with($tag, '#each ')) {
                [$kind, $path] = explode(' ', $tag, 2);
                self::path($path);
                [$body, $stop] = self::block($parts, $i, $depth + 1, $json);
                $otherwise = [];
                if ($kind === '#if' && $stop === 'else') {
                    [$otherwise, $stop] = self::block($parts, $i, $depth + 1, $json);
                }
                if ($stop !== ($kind === '#if' ? '/if' : '/each')) {
                    self::invalid('Mismatched template block.');
                }
                $nodes[] = [$kind, $path, $body, $otherwise];

                continue;
            }
            if (str_starts_with($tag, 'date ')) {
                $args = explode(' ', $tag);
                if ($json || count($args) < 3 || count($args) > 4 || ! in_array($args[2], ['iso', 'date', 'time', 'datetime'], true) || (isset($args[3]) && ! in_array($args[3], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true))) {
                    self::invalid('Invalid date formatter.');
                }
                self::path($args[1]);
                $nodes[] = ['date', $args[1], $args[2], $args[3] ?? 'UTC'];

                continue;
            }
            $kind = str_starts_with($tag, 'json ') ? 'json' : 'value';
            $path = $kind === 'json' ? substr($tag, 5) : $tag;
            if ($json && $kind !== 'json') {
                self::invalid('Webhook substitutions must use json path.');
            }
            self::path($path);
            $nodes[] = [$kind, $path];
        }

        return [$nodes, null];
    }

    private static function path(string $path): void
    {
        if (strlen($path) > 128 || ! preg_match('/^(event|alert|group|item|delivery)(?:\.[A-Za-z0-9_-]+){1,6}$/D', $path)) {
            self::invalid('Unsupported template path.');
        }
    }

    private static function value(array $context, string $path): mixed
    {
        $value = $context;
        foreach (explode('.', $path) as $key) {
            if (! is_array($value) || ! array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }

    private static function text(string $source, array $context, bool $json = false): string
    {
        $budget = 2000;
        $output = '';
        self::emit(self::parse($source, $json), $context, $output, $budget);

        return $output;
    }

    private static function emit(array $nodes, array $context, string &$output, int &$budget): void
    {
        foreach ($nodes as $node) {
            if (--$budget < 0) {
                self::invalid('Template execution budget exhausted.');
            }
            $kind = $node[0];
            if ($kind === 'text') {
                $output .= $node[1];
            } else {
                $value = self::value($context, $node[1]);
                if ($kind === '#if') {
                    self::emit($value ? $node[2] : $node[3], $context, $output, $budget);
                } elseif ($kind === '#each') {
                    if ($value !== null && (! is_array($value) || ! array_is_list($value) || count($value) > 50)) {
                        self::invalid('Loop requires a list of up to 50 entries.');
                    }
                    foreach ($value ?? [] as $item) {
                        if (! is_array($item)) {
                            $item = ['value' => $item];
                        }
                        self::emit($node[2], array_replace($context, ['item' => $item]), $output, $budget);
                    }
                } elseif ($kind === 'json') {
                    $output .= json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                } elseif ($kind === 'date') {
                    if (! is_string($value) || ! preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,6})?(?:Z|[+-]\d\d:\d\d)$/D', $value)) {
                        self::invalid('Date requires an RFC3339 value.');
                    }
                    $date = new DateTimeImmutable($value);
                    $output .= $date->setTimezone(new DateTimeZone($node[3]))->format(match ($node[2]) {
                        'iso' => DATE_ATOM, 'date' => 'Y-m-d', 'time' => 'H:i:s', default => 'Y-m-d H:i:s',
                    });
                } else {
                    if ($value !== null && ! is_scalar($value)) {
                        self::invalid('Use json for structured values.');
                    }
                    $output .= is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
                }
            }
            if (strlen($output) > 32768) {
                self::invalid('Template output exceeds 32 KiB.');
            }
        }
    }

    private static function invalid(string $message): never
    {
        throw ValidationException::withMessages(['template' => $message]);
    }
}
