# ADR 0001: Initial runtime

Status: proposed implementation, pending CI verification.

Use Laravel 13 and PHP 8.4, PostgreSQL and Redis for the planned runtime. Laravel 13 supports PHP 8.3–8.5 (https://laravel.com/php/docs/13.x/releases). PHP 8.4 is the selected baseline. Use PHPUnit 12 and Pint for initial checks. Vue/Inertia/Horizon will be integrated when dependencies can be resolved and their compatibility verified. Composer lockfile must be generated and committed before the foundation gate is complete.
