# ADR 0001: Initial runtime

Status: accepted for initial foundation.

Laravel 13 supports PHP 8.3–8.5; PHP 8.3 is the minimum baseline so the existing development server can run tests without changing system PHP. PHP 8.4 remains compatible. See https://laravel.com/docs/13.x/releases and https://phpunit.de/announcements/phpunit-12.html. PostgreSQL and Redis remain planned runtime services. PHPUnit 12 and Pint are used for checks. Test script invokes PHPUnit directly. Vue/Inertia/Horizon are pending.
