<?php

namespace App\Modules\Scheduling\Domain;

use Cron\CronExpression;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Validation\ValidationException;

final class ScheduleClock
{
    public const FORMAT = 'Y-m-d H:i:s';

    public static function definition(array $input): array
    {
        $kind = $input['kind'] ?? null;
        $zone = $input['timezone'] ?? null;
        if (! is_string($zone) || ! in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            self::invalid('timezone', 'Choose an IANA timezone.');
        }
        if ($kind === 'interval') {
            $seconds = filter_var($input['interval_seconds'] ?? null, FILTER_VALIDATE_INT);
            if ($seconds === false || $seconds < 60 || $seconds > 31536000) {
                self::invalid('interval_seconds', 'Interval must be 60 to 31536000 seconds.');
            }

            return ['seconds' => $seconds];
        }
        if ($kind === 'cron') {
            $cron = trim((string) ($input['cron'] ?? ''));
            if (strlen($cron) > 100 || count(preg_split('/\s+/', $cron)) !== 5 || ! CronExpression::isValidExpression($cron)) {
                self::invalid('cron', 'A valid five-field cron expression is required.');
            }

            return ['cron' => $cron];
        }
        if ($kind === 'once') {
            $at = $input['once_at'] ?? '';
            if (! is_string($at) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})$/D', $at)) {
                self::invalid('once_at', 'Use RFC3339 with an explicit UTC offset.');
            }
            try {
                $date = new DateTimeImmutable($at);
                $errors = DateTimeImmutable::getLastErrors();
                if ($errors !== false && ($errors['error_count'] || $errors['warning_count'])) {
                    self::invalid('once_at', 'Invalid date.');
                }
            } catch (\Exception) {
                self::invalid('once_at', 'Invalid date.');
            }

            return ['at' => self::utc($date)];
        }
        self::invalid('kind', 'Unsupported schedule kind.');
    }

    public static function next(string $kind, array $definition, string $timezone, DateTimeImmutable $after): ?string
    {
        if ($kind === 'once') {
            return self::date($definition['at']) > $after ? $definition['at'] : null;
        }
        if ($kind === 'interval') {
            return self::utc($after->modify('+'.$definition['seconds'].' seconds'));
        }
        // CronExpression supplies calendar candidates in wall-clock time, independent
        // of PHP's normalization of nonexistent local times. Resolve each candidate
        // against actual offsets; skip gaps, use the earlier instant in folds.
        $zone = new DateTimeZone($timezone);
        $local = $after->setTimezone($zone);
        $wall = new DateTimeImmutable($local->format(self::FORMAT), new DateTimeZone('UTC'));
        $cron = new CronExpression($definition['cron']);
        for ($i = 0; $i < 3000; $i++) {
            $candidate = DateTimeImmutable::createFromInterface($cron->getNextRunDate($wall, 0, false, 'UTC'));
            $wall = $candidate;
            $timestamp = $candidate->getTimestamp();
            $offsets = array_unique(array_column($zone->getTransitions($timestamp - 172800, $timestamp + 172800), 'offset'));
            $valid = [];
            foreach ($offsets as $offset) {
                $instant = new DateTimeImmutable('@'.($timestamp - $offset));
                if ($instant->setTimezone($zone)->format(self::FORMAT) === $candidate->format(self::FORMAT)) {
                    $valid[] = $instant->getTimestamp();
                }
            }
            if ($valid !== []) {
                $first = new DateTimeImmutable('@'.min($valid));
                if ($first > $after) {
                    return self::utc($first);
                }
            }
        }
        self::invalid('cron', 'No supported future occurrence found.');
    }

    public static function date(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    public static function utc(\DateTimeInterface $date): string
    {
        return DateTimeImmutable::createFromInterface($date)->setTimezone(new DateTimeZone('UTC'))->format(self::FORMAT);
    }

    private static function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
