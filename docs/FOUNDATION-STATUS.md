# Foundation status

Source implementation: one-time console owner setup, session authentication, locally provisioned accounts, owner-managed workspace memberships, role-based authorization, hashed/expiring scoped API tokens, audit history, health/readiness endpoints, Inertia/Vue/TypeScript UI, MariaDB and Redis runtime configuration, Horizon workers, scheduler, Docker Compose, CI and installation guide.

Verification on isolated Netherlands development environment (PHP 8.3.6, MariaDB 10.11.14, Redis 7.0.15, Node 24.23.0):
- Commit 582511b: SQLite suite 7 tests / 40 assertions, 1 intentionally skipped integration test; MariaDB/Redis suite 7 tests / 45 assertions, no skips. Queue job was consumed using Redis. Pint passed 29 files; Larastan passed.
- Commit 6dca173: TypeScript and Vite production build passed; Composer and npm audits reported no advisories.
- Commit def7296: both lockfiles committed; new clean clone installed from both locks and passed SQLite tests, Pint, TypeScript and Vite build. GitHub CI run 47775157594 passed every step through MariaDB/Redis integration and Compose config validation, but Docker image build failed; full logs were not accessible.
- Commit 41fb5ba: Docker build improvements and Compose runtime smoke test passed CI run [47775657783](https://github.com/AfazTech/alarmer/actions/runs/47775657783).
- Commit 0ef6fb5: [CI run 47775839128](https://github.com/AfazTech/alarmer/actions/runs/47775839128) completed successfully. Verified every required job step: lockfiles, Composer installation and audit, npm clean installation and audit, TypeScript, Vite build, PHP syntax, PHPUnit SQLite suite, Pint, Larastan, MariaDB/Redis integration, Compose validation, Docker image build, runtime smoke test (migrations, liveness/readiness, Horizon status and scheduler listing), and disposable-stack teardown. The new authorization contract and token-expiry/scope tests are included in this verified revision.

P0 acceptance gates passed on the feature branch on 2026-12-07. P0 is complete; P1 remains unimplemented. This is a development foundation, not a production-ready alert platform. No production deployment. Public registration disabled. Horizon dashboard is intentionally denied; trusted CLI operational access only. Composer license metadata is intentionally undecided.
