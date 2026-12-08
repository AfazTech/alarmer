# P4 implementation and verification

2026-12-08. Latest management API and reporting improvements follow commits 6ade410 (read/write developer API), 4971e0d (dry preview), eb39e90 (reports, retention, health), 1108406 (independent concurrency, crash and SQL restore), and 74dfcac (bounded replay and authorized live test). All changes are intended for main, no production deployment.

- Developer API: 93 documented operations; 17 scopes; read/write separation, tenant and role authorization, delegation scope/lifetime ceiling, immutable revisions, explicit idempotent enabled-state actions and stable error codes. Contract test checks route/method and scopes/security schemes; it is not exhaustive response schema validation. Direct CSV export/calendar and local account setup remain UI/CLI-only.
- Simulator: dry-run preview, bounded replay up to 20 receipts, one explicitly authorized marked live test to a verified destination; tested with fakes, zero unauthorized sends and no external sends in testing. Pricing deferred to P5.
- Reporting: dashboard, history, CSV, audit metadata, MTTA/MTTR, provider/channel/receipt outcomes and reversible configuration of irreversible raw-payload pruning. Only normalized original raw payloads are pruned. Full canonical/history retention and persisted rollups remain open; do not silently delete historical identity, accounting or replay data.
- Operations: documented deployment, backup/restore, scaling and incidents; authenticated dead-man check, local metrics; verified SQL import counts; isolated Nginx/PHP-FPM loopback HTTP smoke.
- Reliability/security: real independent processes and Redis, killed worker classified unknown without resend, bounded direct and HTTP load, isolation/authentication/SSRF/secret redaction/replay regression tests.

## Final local evidence

vendor/bin/phpunit -c phpunit.mariadb.xml: 64 tests / 1410 assertions, zero failures or skips.
composer lint: 149 files passed; composer analyse: 130 files, no errors; npm run typecheck and npm run build passed; git diff --check passed.
Management API targeted: 75 assertions; OpenAPI route/scope contract: 367 assertions.
HTTP smoke: 100 accepted and normalized events, zero external deliveries, 116.4 HTTP accepts/s at concurrency 4, p50 31.0 ms and p95 50.2 ms.
Earlier P4 CI runs: 48027140097, 48027657362 and 48028721460 completed successfully.
Latest commit CI not yet verified.

## Outstanding acceptance

P4 is not formally closed. Full canonical/history retention and persisted report rollups, browser interaction tests, sustained load/saturation and release security assessment remain open. Actual production TLS/cutover, encrypted-secret restore, and live external provider qualification require separately authorized staging and suitable credentials. No billing/credits claims before P5. See ROADMAP.md and the individual evidence documents.
