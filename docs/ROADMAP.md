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
Gate: PARTIALLY VERIFIED. All five implementation items are complete; fake-clock escalation, acknowledgement/recovery cancellation, duplicate queue job replay, grouped delivery and advanced graph model round-trip tests passed. Independent concurrent scheduler/worker execution passed on 2026-12-08; see [concurrency evidence](OPERATIONS-TESTS.md). Browser interaction testing remains pending. Earlier P2 CI passed; CI for the new harness remains pending. See [P2 evidence](P2-STATUS.md).

## P3 — Communications and contacts
- [x] Add SMS, phone call, Bale and push drivers; explicit capability declarations and configuration/health/test UI. See [P3 evidence](P3-STATUS.md).
- [x] Add supported inbound email, Telegram, Bale and SMS integrations, plus manual source UI. Native Telegram, Bale polling relay, MTA email pipe, authenticated SMS gateway relay and manual submission. See [inbound](INBOUND.md).
- [x] Implement contacts, verified endpoints, groups, on-call rotations, overrides and calendars. See [P3 evidence](P3-STATUS.md).
- [x] Implement secure interactive actions and supported delivery receipts. See [P3 evidence](P3-STATUS.md).
- [x] Complete provider-instance management, rate limits and isolated worker workloads. Personal/managed providers, installation SMTP profiles, destination reassignment, cross-workspace managed rate limit and real Redis gateway worker isolation. See [provider instances](PROVIDERS.md).
Gate: all seven outbound channel contracts tested with fakes; actual provider live tests only when credentials and explicit authorization are available; callback replay and permission tests pass.

## P4 — Developer experience and operations
- [ ] Complete scoped developer API and OpenAPI documentation/examples, pagination and consistent errors. Partial: scoped inventory/detail endpoints, rule revision read/publish, source creation, manual event submission and alert actions, plus initial OpenAPI contract. Full management API parity remains open. See [developer API](DEVELOPER-API.md).
- [ ] Implement simulator dry run, authorized live test and historical sandbox replay with traces. Partial: read-only single-event dry run with source adapter, published rule revision, condition/recipient/timing/render trace and historical receipt projection, plus web/API access. Stateful historical replay and rule-level live test remain open. See [simulator](SIMULATOR.md).
- [ ] Complete reporting, alert/delivery history, retention, audit, exports and dashboard. Partial: workspace reports, MTTA/MTTR, channel and provider outcomes, cursor history, CSV export and opt-in raw payload retention implemented. Full canonical/history retention and rollups remain open. See [reporting](REPORTING.md).
- [ ] Document deployment, backup/restore, upgrades, worker scaling, metrics, dead-man monitoring and incident procedures. Partial: scheduler heartbeat, local operational metrics, authenticated dead-man endpoint and operations runbook. SQL backup/restore drill passed; production deployment remains unverified. See [operations](OPERATIONS.md).
- [ ] Run load, crash/recovery, security and isolation tests; document actual capacity limits. Partial: independent two-process scheduler/worker race, real worker termination and unknown-outcome recovery, bounded 100-event local benchmark, isolated SQL backup/restore passed. Extended load, browser and release security assessment remain open. See [operational test evidence](OPERATIONS-TESTS.md).
Gate: self-hosted release supports complete end-to-end flows and reproducible deployment; dry run never sends notifications or spends credit.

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
