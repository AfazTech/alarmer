# Foundation status

Source implementation: one-time console owner setup, session authentication, locally provisioned accounts, owner-managed workspace memberships, role-based authorization, hashed/expiring scoped API tokens, audit history, health/readiness endpoints, Inertia/Vue/TypeScript UI, MariaDB and Redis runtime configuration, Horizon workers, scheduler, Docker Compose, CI and installation guide.

Verification on isolated Netherlands development environment (PHP 8.3.6, MariaDB 10.11.14, Redis 7.0.15, Node 24.23.0):
- Commit 582511b: SQLite suite 7 tests / 40 assertions, 1 intentionally skipped integration test; MariaDB/Redis suite 7 tests / 45 assertions, no skips. Queue job was consumed using Redis. Pint passed 29 files; Larastan passed.
- Commit 6dca173: TypeScript and Vite production build passed; Composer and npm audits reported no advisories.
- Commit def7296: both lockfiles committed; new clean clone installed from both locks and passed SQLite tests, Pint, TypeScript and Vite build. GitHub CI run 47775157594 passed every step through MariaDB/Redis integration and Compose config validation, but Docker image build failed; full logs were not accessible.
- Subsequent Docker build improvements and smoke-test workflow are pending CI verification. New authorization contract, token-expiry tests and session encryption config require verification.

P0 remains in progress until all roadmap gates pass. No production deployment. Public registration disabled. Horizon dashboard is intentionally denied; trusted CLI operational access only. Composer license metadata is intentionally undecided.
