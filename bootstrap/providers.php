<?php

use App\Modules\Adapters\AdaptersServiceProvider;
use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Ingestion\IngestionServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    IdentityServiceProvider::class,
    IngestionServiceProvider::class,
    AdaptersServiceProvider::class,
];
