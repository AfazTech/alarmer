<?php

namespace App\Modules\Adapters\Domain;

use App\Modules\Ingestion\Domain\CanonicalEvent;

final class Presets
{
    public static function zabbix(): string
    {
        // Explicit one-event webhook template, not the Zabbix API response format.
        return CanonicalEvent::stableJson([
            'version' => 1,
            'fields' => [
                'event_id' => ['path' => '$.event_id', 'convert' => 'string'],
                'external_alert_id' => ['path' => '$.problem_id', 'convert' => 'string'],
                'type' => ['constant' => 'zabbix.trigger'],
                'title' => ['path' => '$.name'],
                'message' => ['path' => '$.message', 'default' => ''],
                'resource' => ['path' => '$.host', 'default' => 'unknown'],
                'occurred_at' => ['path' => '$.timestamp', 'convert' => 'unix_seconds'],
                'status' => ['path' => '$.value', 'convert' => 'string', 'values' => [['from' => '1', 'to' => 'firing'], ['from' => '0', 'to' => 'recovery']]],
                'severity' => ['path' => '$.severity', 'default' => '0', 'convert' => 'string', 'values' => [
                    ['from' => '0', 'to' => 'unknown'], ['from' => '1', 'to' => 'info'], ['from' => '2', 'to' => 'warning'], ['from' => '3', 'to' => 'error'], ['from' => '4', 'to' => 'critical'], ['from' => '5', 'to' => 'critical'],
                ]],
            ],
        ]);
    }

    public static function sample(): string
    {
        return '{"event_id":"10254","problem_id":"10254","name":"BGP Session Down","host":"EDGE-01","timestamp":1796637600,"value":"1","severity":"4"}';
    }
}
