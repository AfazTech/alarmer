<?php

use App\Modules\Adapters\AdaptersServiceProvider;
use App\Modules\Alerts\AlertsServiceProvider;
use App\Modules\Contacts\ContactsServiceProvider;
use App\Modules\Delivery\DeliveryServiceProvider;
use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Ingestion\IngestionServiceProvider;
use App\Modules\Reporting\ReportingServiceProvider;
use App\Modules\Rules\RulesServiceProvider;
use App\Modules\Scheduling\SchedulingServiceProvider;
use App\Modules\Templates\TemplatesServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    IdentityServiceProvider::class,
    IngestionServiceProvider::class,
    AdaptersServiceProvider::class,
    DeliveryServiceProvider::class,
    ContactsServiceProvider::class,
    RulesServiceProvider::class,
    AlertsServiceProvider::class,
    SchedulingServiceProvider::class,
    TemplatesServiceProvider::class,
    ReportingServiceProvider::class,
];
