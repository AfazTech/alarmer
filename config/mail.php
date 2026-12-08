<?php

return [
    'default' => env('MAIL_MAILER', 'log'),
    'mailers' => array_replace([
        'smtp' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME', 'smtps'),
            'host' => env('MAIL_HOST'),
            'port' => env('MAIL_PORT', 465),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),
            'timeout' => 15,
        ],
        'log' => ['transport' => 'log'],
    ], json_decode((string) env('ALARMER_SMTP_MAILERS', '{}'), true) ?: []),
    'from' => ['address' => env('MAIL_FROM_ADDRESS'), 'name' => env('MAIL_FROM_NAME', 'Alarmer')],
];
