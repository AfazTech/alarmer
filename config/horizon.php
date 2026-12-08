<?php

use Illuminate\Support\Str;

return [
    'domain' => null,
    'path' => 'horizon',
    'use' => 'default',
    'prefix' => env('HORIZON_PREFIX', Str::slug(env('APP_NAME', 'Alarmer'), '_').'_horizon:'),
    'middleware' => ['web'],
    'waits' => ['redis:default' => 60, 'redis:ingestion' => 60, 'redis:delivery' => 60, 'redis:delivery-gateway' => 60],
    'trim' => ['recent' => 60, 'pending' => 60, 'completed' => 60, 'recent_failed' => 10080, 'failed' => 10080, 'monitored' => 10080],
    'metrics' => ['trim_snapshots' => ['job' => 24, 'queue' => 24]],
    'fast_termination' => false,
    'memory_limit' => 128,
    'defaults' => [
        'supervisor-default' => [
            'connection' => 'redis', 'queue' => ['default', 'ingestion'], 'balance' => 'auto',
            'autoScalingStrategy' => 'time', 'maxProcesses' => 4, 'minProcesses' => 1,
            'maxTime' => 0, 'maxJobs' => 0, 'memory' => 128, 'tries' => 1, 'timeout' => 60, 'nice' => 0,
        ],
    ],
    'environments' => ['*' => ['supervisor-gateway' => ['connection' => 'redis', 'queue' => ['delivery-gateway'], 'balance' => 'simple', 'maxProcesses' => 2, 'minProcesses' => 1, 'maxTime' => 0, 'maxJobs' => 0, 'memory' => 128, 'tries' => 1, 'timeout' => 60, 'nice' => 0], 'supervisor-default' => ['maxProcesses' => 4], 'supervisor-delivery' => ['connection' => 'redis', 'queue' => ['delivery'], 'balance' => 'auto', 'autoScalingStrategy' => 'time', 'maxProcesses' => 4, 'minProcesses' => 1, 'maxTime' => 0, 'maxJobs' => 0, 'memory' => 128, 'tries' => 1, 'timeout' => 60, 'nice' => 0]]],
];
