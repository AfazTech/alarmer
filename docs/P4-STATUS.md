# P4 implementation and verification

2026-12-08: all five roadmap implementation items and local acceptance passed. Direct main commits. No production deployment or actual provider delivery.

- API: 97 documented operations, 18 scopes, scoped authorization, delegation bounds, immutable revisions, idempotent enabled-state actions and stable error codes. Contract checks methods and scopes, not exhaustive response schema validation. Direct CSV export/calendar and local account setup remain UI/CLI-only.
- Simulator: dry-run, replay up to 20 receipts, explicitly authorized marked live test to one verified destination. Tested with fakes; no external sends. Pricing deferred to P5.
- Reports: dashboard, cursor history, CSV, audit, MTTA/MTTR, provider/channel/receipt outcomes, independent opt-in raw and completed-history retention, persisted daily UTC snapshots. Redaction preserves IDs, hashes, correlation, deduplication, timings, state, receipts and audit metadata. Old historical payload preview/replay returns 410. Active alerts and pending deliveries/decisions protected. Snapshots represent creation cohort state at generation time.
- Operations: deployment, backup/restore, scaling and incident runbook, authenticated dead-man check, local metrics, verified SQL import counts, isolated Nginx/PHP-FPM loopback HTTP smoke.
- Reliability/security: real independent processes and Redis, killed worker classified unknown without resend, bounded direct and HTTP loads, isolation/authentication/SSRF/secret redaction/replay tests. Chromium verified sign-in, destination creation, form/visual/JSON graph round trip and publish, dry run, explicit live-send confirmation guard, retention enable/disable, report snapshot and logout. DB confirmed one rule, one rollup, no probes/deliveries and retention disabled.

## Local evidence

Before final browser-driven web throttle prefix fix: MariaDB/Redis PHPUnit: 65 tests / 1483 assertions, zero failures or skips; Pint 152 files; Larastan 133 files, no errors; TypeScript, Vite build and diff check passed. Final web route prefix change passed targeted Pint and actual HTTP/browser smoke. Rollup refresh, simulator live and replay each have independent five-per-minute web throttle buckets.
Final HTTP/browser run: 100 accepted and normalized events, zero external deliveries; concurrency 4, 145.5 accepts/s, p50 25.4 ms, p95 40.1 ms. Bounded local measurement, not sustained production capacity.
Earlier P4 commits: 6ade410, 4971e0d, eb39e90, 1108406, 74dfcac, 2505afb. GitHub CI run 48031495745 passed for 2505afb; final revision CI pending.

## Reproduce browser smoke

Fresh disposable alarmer_test MariaDB database and private Redis Unix socket, non-root, no .env, APP_ENV=testing, DB_CONNECTION=mysql, DB_SOCKET and REDIS_HOST private sockets, isolated REDIS_PREFIX, test APP_KEY, ALARMER_HTTP_SMOKE=1. Build Vue assets. Install Playwright 1.65.2 and Chromium headless shell into disposable directory outside app, including required OS libraries. Set ALARMER_BROWSER_TEST=1, ALARMER_PLAYWRIGHT_MODULE to absolute playwright/index.mjs and PLAYWRIGHT_BROWSERS_PATH to browser directory. Run bash tests/Integration/http-smoke.sh. Loopback only, external browser requests blocked, no Queue live test click. Never run on production data.

## Production qualification outstanding

Sustained load/saturation, independent release security assessment, actual production TLS/cutover, encrypted-secret restoration and real external provider qualification require separately authorized staging and suitable credentials. Retention minimizes content rather than erasing all personal data; account deletion and billing belong to P5. P4 completion is not approval for public access or deployment.
