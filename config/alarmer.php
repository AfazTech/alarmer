<?php

return [
    'managed_providers' => json_decode((string) env('ALARMER_MANAGED_PROVIDERS', '{}'), true) ?: [],
];
