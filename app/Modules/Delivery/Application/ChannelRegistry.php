<?php

namespace App\Modules\Delivery\Application;

use App\Modules\Delivery\Domain\ChannelDriver;
use Illuminate\Validation\ValidationException;

final class ChannelRegistry
{
    /** @var array<string, ChannelDriver> */
    private array $drivers = [];

    public function __construct(iterable $drivers)
    {
        foreach ($drivers as $driver) {
            if (isset($this->drivers[$driver->channel()])) {
                throw new \LogicException('Duplicate channel registration.');
            }
            $this->drivers[$driver->channel()] = $driver;
        }
    }

    public function get(string $channel): ?ChannelDriver
    {
        return $this->drivers[$channel] ?? null;
    }

    public function capabilities(): array
    {
        return array_map(fn (ChannelDriver $driver) => $driver->capabilities(), $this->drivers);
    }

    public function configuration(string $channel, array $input): array
    {
        $driver = $this->get($channel);
        if (! $driver) {
            throw ValidationException::withMessages(['channel' => 'Unsupported channel.']);
        }

        return $driver->configuration($input);
    }

    public static function message(array $payload): string
    {
        $body = self::baseMessage($payload);
        if (isset($payload['action_url'])) {
            $link = "\nAcknowledge: ".$payload['action_url'];

            return mb_substr($body, 0, max(0, 4000 - mb_strlen($link))).$link;
        }

        return $body;
    }

    private static function baseMessage(array $payload): string
    {
        if (isset($payload['rendered']['body'])) {
            return $payload['rendered']['body'];
        }
        if (isset($payload['group'])) {
            $lines = ['Grouped alerts ('.$payload['group']['count'].')'];
            foreach ($payload['group']['members'] as $member) {
                $lines[] = '['.$member['severity'].'] '.$member['title'].' ('.$member['alert_id'].')';
            }

            return implode("\n", $lines);
        }
        $event = $payload['event'];

        return '['.$event['severity'].'] '.(($payload['phase'] ?? null) === 'recovery' ? 'Resolved: ' : '').$event['title']."\n".($event['message'] ?? '')."\nAlert: ".$payload['alert_id'];
    }
}
