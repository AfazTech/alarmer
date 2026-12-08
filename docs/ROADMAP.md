# Development roadmap

All items start incomplete. Do not mark a checkbox until the feature works and its acceptance evidence is recorded. Phases may be split into small vertical slices, but dependencies and quality gates must be respected. For implementation evidence and outstanding acceptance checks, see [FOUNDATION-STATUS.md](FOUNDATION-STATUS.md).

## P0 — Foundation
- [x] Bootstrap supported Laravel/PHP stack, lock dependencies, configure environment and Compose (MariaDB, Redis, web, worker, scheduler).
- [x] Create modular conventions, shared contracts, CI, formatter/static analysis, test suite and ADR log.
- [x] Implement owner setup, authentication, workspace membership, RBAC, scoped API tokens; registration disabled by default.
- [x] Establish app shell, health endpoints, secret handling, audit baseline and migrations.
Gate: PASSED on 2026-12-07 ([CI run 47775839128](https://github.com/AfazTech/alarmer/actions/runs/47775839128), commit `0ef6fb5`). clean install documented; automated tests prove cross-workspace authorization; CI runs build/tests, including MariaDB integration; no real credentials.

## P1 — Reliable vertical slice
- [x] Implement native API and webhook source, authenticated durable ingress, canonical contract and transactional outbox. See [ingress evidence](INGRESS.md).
- [x] Implement versioned adapters, built-in initial mapping and custom mapping with preview. See [adapter evidence](ADAPTERS.md).
- [x] Implement alert lifecycle, deduplication, correlation identity and timeline. See [P1 evidence](P1-STATUS.md).
- [x] Implement basic versioned rules (typed conditions, routing), provider/destination contracts and Telegram/email/webhook initial drivers. See [P1 evidence](P1-STATUS.md).
- [x] Implement queue workers, durable attempts, retry/backoff, failure tracking, idempotency, rate limits and basic UI/API. See [P1 evidence](P1-STATUS.md).
Gate: PASSED on 2026-12-07 in the isolated Netherlands MariaDB/Redis test environment, including authenticated event, typed rule matching, fake delivery, trace, deduplication, matching recovery, lost Redis job replay and duplicate delivery with repeated worker invocations. See [P1 evidence](P1-STATUS.md). GitHub [CI run 47890156099](https://github.com/AfazTech/alarmer/actions/runs/47890156099) passed on P1 commit 8b3be9a.

## P2 — Policy and scheduler
- [x] Implement cron, interval and one-time scheduled sources; durable scheduler, timezone/DST/missed-run rules. See [scheduler evidence](SCHEDULING.md).
- [x] Implement delays, grouping, silence/maintenance, repeat, escalation, acknowledgement and all resolution modes. See [P2 implementation and evidence](P2-STATUS.md).
- [x] Implement failover, cancellation, priority and storm controls. See [policy controls evidence](POLICY-CONTROLS.md).
- [x] Implement form builder, visual builder, shared graph validator and immutable version publishing/rollback. See [P2 implementation and evidence](P2-STATUS.md).
- [x] Implement template library and inline templates, channel-aware preview. See [P2 implementation and evidence](P2-STATUS.md).
Gate: PASSED locally on 2026-12-08. All five implementation items are complete; fake-clock escalation, acknowledgement/recovery cancellation, duplicate queue job replay, grouped delivery and advanced graph model round-trip tests passed. Independent concurrent scheduler/worker execution passed on 2026-12-08; see [concurrency evidence](OPERATIONS-TESTS.md). Actual Chromium form/visual/JSON round trip and publish passed. Earlier P2 CI passed; CI for the concurrency harness passed (run 48027657362). See [P2 evidence](P2-STATUS.md).

## P3 — Communications and contacts
- [x] Add SMS, phone call, Bale and push drivers; explicit capability declarations and configuration/health/test UI. See [P3 evidence](P3-STATUS.md).
- [x] Add supported inbound email, Telegram, Bale and SMS integrations, plus manual source UI. Native Telegram, Bale polling relay, MTA email pipe, authenticated SMS gateway relay and manual submission. See [inbound](INBOUND.md).
- [x] Implement contacts, verified endpoints, groups, on-call rotations, overrides and calendars. See [P3 evidence](P3-STATUS.md).
- [x] Implement secure interactive actions and supported delivery receipts. See [P3 evidence](P3-STATUS.md).
- [x] Complete provider-instance management, rate limits and isolated worker workloads. Personal/managed providers, installation SMTP profiles, destination reassignment, cross-workspace managed rate limit and real Redis gateway worker isolation. See [provider instances](PROVIDERS.md).
Gate: all seven outbound channel contracts tested with fakes; actual provider live tests only when credentials and explicit authorization are available; callback replay and permission tests pass.

## P4 — Developer experience and operations
- [x] Complete scoped developer API and OpenAPI documentation/examples, pagination and consistent errors. 97 documented operations, explicit management actions, scoped delegation, raw JSON fidelity, metadata inventory and route/scope contract tests. Session/CLI-only operations and direct CSV/calendar actions remain documented exceptions. See [developer API](DEVELOPER-API.md).
- [x] Implement simulator dry run, authorized live test and historical sandbox replay with traces. Bounded replay of up to 20 receipts, one explicitly authorized marked live test to a verified destination; cost unknown before P5 tariffs. See [simulator](SIMULATOR.md).
- [x] Complete reporting, alert/delivery history, retention, audit, exports and dashboard. Reports, CSV, independent opt-in raw and completed-history content retention, and persisted daily snapshots verified. See [reporting](REPORTING.md).
- [x] Document deployment, backup/restore, upgrades, worker scaling, metrics, dead-man monitoring and incident procedures. Runbook, heartbeat, isolated SQL restore and reproducible loopback Nginx/PHP-FPM smoke passed. Production TLS/cutover remains unverified. See [operations](OPERATIONS.md).
- [x] Run load, crash/recovery, security and isolation tests; document measured operating bounds. Independent processes, killed-worker recovery, bounded 100-event direct and HTTP loads, authenticated HTTP isolation and regression security tests passed. Actual Chromium browser workflow passed. Sustained saturation and independent release security assessment remain production qualification tasks. See [operational test evidence](OPERATIONS-TESTS.md).
Gate: PASSED locally on 2026-12-08. All five items verified: API, simulator, reporting, retention, daily snapshots, HTTP ingress/Redis, concurrency, crash, SQL restore and actual Chromium browser workflows. Production qualification (sustained capacity, independent release security assessment, real provider credentials, TLS/cutover and encrypted-secret restore) remains outstanding. No production deployment or real provider sends. See [P4 evidence](P4-STATUS.md).

## P5 — Optional public SaaS
- [ ] Implement gated registration and workspace onboarding, tenant quotas, abuse prevention and admin controls.
- [ ] Implement personal/managed provider selection and versioned tariffs, append-only ledger, credit reservation/settlement/reconciliation and usage reports.
- [ ] Implement chosen payment provider, wallet top-ups, optional plans/subscriptions and signed payment callbacks.
- [ ] Implement billing/security/privacy gates, deletion/retention policies and support/admin auditing.
Gate: adversarial cross-workspace tests; concurrent reservations cannot overspend; duplicates/unknown delivery outcomes cannot silently double charge; payment reconciliation verified. Public access remains disabled until owner approval.

## Evidence template

For each completed task record: phase/task ID, commit or PR, acceptance scenarios, exact test/lint/build commands and outcomes, migrations/config changes, operational notes, known limitations. Use separate ADRs for material architecture decisions. Keep unchecked any work blocked by credentials, infrastructure or missing tests; document precisely what is blocked. Do not deploy to production solely because a roadmap box is checked.

## Initial ADR topics

- Framework/runtime versions and supported deployment target.
- Database/queue/outbox semantics and recovery guarantees.
- Workspace isolation and authorization model.
- Rule graph format, versioning and lossless UI conversion.
- Scheduler occurrence identity and DST policies.
- Provider capabilities, uncertain delivery and charging semantics.
- SaaS launch gates and payment/tariff choices when P5 begins.
