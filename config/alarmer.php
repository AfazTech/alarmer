<?php

return [
    'deadman_token' => env('ALARMER_DEADMAN_TOKEN'),
    'managed_providers' => json_decode((string) env('ALARMER_MANAGED_PROVIDERS', '{}'), true) ?: [],
];
