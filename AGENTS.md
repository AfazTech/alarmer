# Alarmer — coding agent instructions

These instructions apply to the entire repository. Read README.md, docs/PLAN.md, docs/ARCHITECTURE.md, docs/ALERT-CONTRACT.md and docs/ROADMAP.md before implementing anything. Product requirements and non-goals are authoritative; record a decision in an ADR if a technical choice changes the documented design. Do not silently change product scope.

## Mission and non-goals

Build a Laravel-based alert management and notification platform, initially self-hosted for one owner, with workspace isolation and a path to public SaaS. Alarmer receives or schedules alerts, normalizes, evaluates user-defined policies and delivers notifications. Do not implement infrastructure polling, metrics collection, SNMP traps, syslog ingestion, topology discovery, generic automation, arbitrary code execution, external plugin marketplace or auto-remediation. Webhook actions are notification/integration deliveries, not arbitrary job execution.

## Work protocol

1. Inspect the latest target branch, existing code, migrations, tests, dependencies and roadmap. Do not assume a framework version or that a feature already exists.
2. Select the next incomplete work package or the explicit user task; identify its acceptance criteria, dependencies and risks. Keep changes scoped. Technical details follow engineering best practices; ask only for material product decisions or destructive actions.
3. Implement a complete vertical slice: backend, persistence, authorization, validation, API, UI where required, queue behavior, tests, docs and relevant operational config. No placeholder buttons, fake data in production, TODO-only features or success responses before durable acceptance.
4. Run relevant tests, formatter, static analysis and frontend build as available. Add regression tests for fixes. Report actual commands/results and blocked checks. Never claim tests, deployment or verification that did not occur.
5. Review the diff for tenant leaks, concurrency, retries, secrets and compatibility. Update roadmap checkboxes only when acceptance criteria have real evidence. Document remaining work and operational changes.
6. Keep commits focused and understandable. Do not overwrite unrelated work, force-push, rewrite history, deploy or alter production data unless explicitly authorized. Commit and push directly to `main` for all development tasks. Do not create branches or pull requests unless the user explicitly requests them. Preserve existing history and never force-push.

## Architecture rules

- Laravel modular monolith, internal modules only. Use explicit service providers, contracts, DTOs and domain/application boundaries; avoid circular dependencies and cross-module table writes. No external plugin loader or marketplace in scope.
- Use Laravel conventions, strict typing where practical, dependency injection, Form Requests, policies, resources and thin controllers. Keep domain logic out of controllers, views, queue wrappers and Eloquent observers. Avoid speculative abstractions.
- Queue external delivery, inbound processing, scheduled executions and other slow work. Separate workloads and bound concurrency per workspace/provider. Jobs carry IDs rather than credentials or full payloads.
- MariaDB (InnoDB, utf8mb4) is the authoritative production database. Use portable MySQL-compatible SQL and Laravel schema APIs; no PostgreSQL dependency or PostgreSQL-specific SQL/types. SQLite is permitted for fast tests only; verify database integration and concurrency against MariaDB. Redis remains the cache/queue backend, not the database of record.
- Database is authoritative. Use transactional outbox, unique constraints, state guards and atomic transitions. Queue delivery is at least once; design every consumer to be idempotent. Do not promise exactly-once external delivery.
- Schedulers use durable due records, atomic leases/claims and deterministic occurrence keys; recover missed work according to the policy. Do not rely only on in-memory timers or a single worker. Recheck alert state, rule version, authorization, suppression and budget before dispatch.
- Published rule revisions are immutable. Active executions are pinned to their revision unless explicitly migrated via an audited operation. Keep attempt history. Form and visual builders use one versioned graph contract; never silently drop unsupported nodes during conversion.
- No hardcoded routing, severity thresholds, retry counts or escalation decisions in core. Defaults may be safe and documented but workspace/user configuration controls behavior within administrator safety limits.
- Source transport, adapter, destination, provider and schedule are independent concepts. Module capabilities are declared, not inferred. Unsupported inbound, interactive, delivery-receipt or idempotency capabilities must be shown as unsupported.
- Use UTC for storage and explicit IANA time zones for schedules. Define DST and missed-run behavior; test ambiguous/nonexistent local times.

## Security and privacy (mandatory)

- Every tenant-owned query, job, API token, cache key, file and notification action is scoped to its workspace. Use policy checks on every entry point; never trust workspace ID from a payload. Test cross-tenant access, including async execution.
- Encrypt provider credentials, keep keys outside source control, mask secrets in UI/logs and never put actual tokens, real contact data or credentials in fixtures. Use least privilege, secret rotation and audit trails.
- Validate inbound payload size, shape, rate and authentication; verify webhook signatures/replay windows where supported. No arbitrary eval, shell execution, unsafe template expressions or unrestricted regex/graph execution.
- Prevent outbound SSRF: validate destinations, block private/link-local/metadata addresses by default, protect DNS resolution and redirects, apply egress policies and timeouts. Self-hosted private endpoints require explicit administrator allowlisting.
- Interactive actions must be short-lived, authenticated, scoped to recipient/workspace/alert/action, replay-resistant and audited; never treat receipt of a bot callback as sufficient authorization.
- Public registration, managed providers and billing are feature gated. Enforce quotas and credit reservations atomically before paid delivery; use an append-only ledger, integer minor units, idempotent transactions and reconciliation. Never double charge retries or automatically retry uncertain paid sends without safeguards.
- Keep raw payloads and rendered messages subject to access control, redaction and retention. Avoid logging sensitive bodies by default.

## API, UI and quality

- Developer REST API under /api/v1; document contracts and errors with OpenAPI. UI uses the same application services and permission checks. API scopes and pagination required; avoid breaking existing clients.
- UI should be clean, compact, responsive, accessible and consistent. Every list needs useful filters/pagination as appropriate; clear loading, empty, error and success states. No cosmetic-only settings or dead controls. Avoid unnecessary visual clutter.
- Use sandboxed templates with bounded loops/output, channel-aware escaping, deterministic rendering and preview. Simulations must never call real providers, enqueue live deliveries or consume real credit.
- Add unit, feature and integration tests as appropriate; cover duplicate events, races, worker crashes, retry/failover, cancellation, recovery, authorization, time zones, credit and invalid input. Fake providers in CI; never send live SMS/calls during automated testing.
- Prefer supported stable dependencies compatible with the runtime; verify official docs before pinning versions. Commit lockfiles; do not make unrelated dependency upgrades.
- Expose operational health, queue lag, delivery error metrics and correlation IDs; avoid high-cardinality/sensitive metric labels. Deployments must be reproducible with documented worker/scheduler commands and migration/rollback strategy.

## Definition of done

Acceptance criteria met; implementation and migrations complete; authorization/validation and failure paths tested; relevant tests/lint/build passed or limitations explicitly documented; API/UI/docs consistent; roadmap updated with evidence; no secrets or unrequested scope. If blocked, record exact blocker and partial completion, not a false checkmark.
