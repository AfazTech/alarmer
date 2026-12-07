# Technical architecture

## 1. Baseline

Laravel modular monolith with independently scalable HTTP, scheduler and queue-worker processes from one codebase. Proposed baseline: supported stable PHP/Laravel, MariaDB, Redis for cache/queue/locks, Laravel Horizon for Redis workers, Vue + TypeScript with Inertia for web UI and a graph editor, containerized local/production setup. Verify official compatibility and existing repository constraints when implementing; no exact versions are asserted. MariaDB is the source of truth; Redis is not the sole durable record of business state. Avoid microservices until measured requirements justify them.

```mermaid
flowchart TD
  A[External transports] --> B[Authenticated ingestion]
  S[Scheduled or manual source] --> B
  B --> C[Durable event and outbox]
  C --> D[Adapter and canonical validation]
  D --> E[Rule evaluation and alert lifecycle]
  E --> F[Durable execution steps]
  F --> G[Delivery dispatcher]
  G --> H[Provider modules]
  H --> I[Receipts and interactive actions]
  I --> E
  F --> J[Timeline and metrics]
  G --> J
```

## 2. Modules and boundaries

Use app/Modules/<Module>/{Domain,Application,Infrastructure,Presentation} as a convention, not a requirement to create empty layers. Register via internal service providers. Keep shared primitives small (IDs, clock, workspace context, error contracts). Prefer application services and explicit domain events to cross-module model mutation.

| Module | Owns |
| --- | --- |
| Identity / Workspaces | Users, memberships, roles, permissions, API keys, workspace context |
| Modules | Internal registration, capabilities, configuration schema, activation, instance lifecycle |
| Sources / Ingestion | Authenticated source instances, envelopes, durable receipt, ingress limits |
| Adapters | Versioned mapping definitions, canonical validation, built-in adapters |
| Scheduling | Schedule types, next occurrences, due claims, calendars, time zones |
| Rules | Drafts, published revisions, graph validation, deterministic conditions |
| Alerts | Identity, lifecycle, deduplication, grouping, acknowledgements, suppression, timeline |
| Execution | Policy step state, delayed steps, cancellation, escalation, retry/fallback decisions |
| Providers / Delivery | Channel drivers, instances, destination binding, attempts, receipts, health |
| Contacts / OnCall | Contacts, endpoints, groups, rotation, overrides and recipient resolution |
| Templates | Versioned reusable and inline templates, sandboxed rendering |
| Interactions | Signed callbacks, identity binding, permission checks, action replay prevention |
| Simulation | Dry run, sandbox replay, live test plans and trace |
| Billing / Quotas | Managed tariffs, reservations, ledger, limits, payment reconciliation |
| Reporting / Audit | Read models, audit events, reporting and retention |
| Developer API | Versioned public API, OpenAPI, scoped tokens and consistent error model |

Internal contracts (illustrative, refine with tests): SourceTransport validates/authenticates a transport and emits an ingress envelope; Adapter normalizes envelopes into canonical events; SchedulerStrategy computes next occurrences without executing deliveries; ConditionEvaluator is deterministic; ProviderDriver declares capabilities, validates config, delivers a prepared request and optionally handles receipts; TemplateRenderer renders a bounded typed context. ProviderDriver may expose test connectivity and cost estimates; absent capabilities are explicit. Core owns retry/failover, persistence, access checks and billing, not provider drivers.

## 3. Conceptual persistence

Use ULID/UUID identifiers where useful, foreign keys, composite unique constraints, UTC timestamps, indexed workspace_id and due_at fields. Prefer typed columns for state/identity and portable JSON columns for versioned extension configuration. Use InnoDB, utf8mb4 and portable MySQL-compatible schema operations. Enforce unique active alert identity with a dedicated uniquely keyed active-identity table or nullable active marker, rather than a partial unique index. Verify transactional claims and concurrency on MariaDB; SQLite is for fast tests, not the production target. All tenant-owned rows include workspace_id or an enforced equivalent; use composite foreign keys where practical to prevent cross-tenant references.

| Tables / aggregates | Key constraints |
| --- | --- |
| users, workspaces, memberships, roles, api_keys | unique membership; token hash/scopes; revocation |
| module_instances, sources, adapters, adapter_versions | workspace ownership, encrypted secret references, immutable published mappings |
| events, normalized_events, ingress_rejections | unique workspace/source/event identity; raw retention; normalization outcome |
| rules, rule_versions, rule_source_bindings | immutable published graph; active version pointer |
| alerts, alert_occurrences, alert_groups | unique active identity within rule/workspace; transactional lifecycle |
| acknowledgements, silences, alert_timeline | actor, scope, timestamps and expiration |
| schedules, schedule_occurrences, execution_steps | unique logical occurrence/step keys, due timestamps, claims/leases |
| provider_instances, destinations, delivery_attempts, provider_receipts | deterministic delivery key, attempt counter, receipt deduplication |
| contacts, contact_endpoints, contact_groups, oncall_schedules, shifts, overrides | verified endpoints, workspace scope |
| templates, template_versions | published immutable revision |
| interaction_tokens, simulations, simulation_traces | expiration, single-use where needed, separate test state |
| outbox_messages, consumer_inbox, failed_jobs | durable handoff and consumer deduplication |
| wallets, ledger_entries, credit_reservations, tariffs, payment_events, usage_counters | append-only ledger, unique transaction keys, atomic reserve, no negative available balance |
| audit_logs, report_rollups | workspace scope, retention and indexes |

These are conceptual tables, not a migration checklist. Normalize as needed and avoid redundant tables until feature requires them.

## 4. Execution semantics

Ingress authenticates and binds source/workspace, validates limits, persists envelope + outbox transactionally, returns 202 only after durable acceptance. Relay publishes work; duplicate publishes are expected. Worker normalizes with the selected adapter revision, evaluates rule revision, atomically creates/updates alert and records due execution steps. Use unique keys and guarded transactions to handle races. Separate queue classes for ingestion, evaluation, due steps, delivery (by channel/provider workload), receipts and maintenance; bound per-provider/workspace concurrency. Protect high-priority deliveries from storms without starving other work.

Execution graph uses bounded directed acyclic control flow (conditions, notification, delay, escalation/fallback, finish); repeat is an explicit bounded/scheduled construct, not an arbitrary cycle. Node IDs are stable, edges typed, input schemas validated. No arbitrary executable user code. Pin graph, adapter and template revisions for reproducible executions; retain references until history expires. Resolve contact/on-call assignments at delivery time unless rule explicitly requests a snapshot.

Scheduler claims due rows with transactional locking or atomic leases; occurrence key derived from schedule and logical scheduled time; reclaims abandoned leases. Distinguish cancellation from in-flight external calls. Recheck lifecycle, suppression, user policy, recipient authorization, quotas and credit immediately before send. Acknowledgement stops steps conditioned on unacknowledged status, not every possible action. Resolution prevents further applicable escalation/reminders; cannot unsend an accepted external request.

Delivery attempt state: queued, sending, accepted, delivered (when provider confirms), retryable_failure, permanent_failure, unknown, cancelled. Accepted is not delivered. Record provider idempotency token where available, message/receipt IDs and error class; reconcile unknown outcomes before retrying costly or non-idempotent sends. Respect provider Retry-After, bounded exponential backoff and jitter; fallback only under configured outcome conditions. Dead-letter exhausted work with authorized replay and audit. No exactly-once guarantee outside provider boundary.

## 5. Security and operations

Workspace scoping throughout repositories, policies, callbacks, workers, cache keys, storage and report queries. Public registration off initially. Role baseline owner/admin/operator/viewer with granular permissions and scoped tokens; admin cross-workspace access explicitly audited. Encrypt secrets; secure credential rotation; validate signed requests, callback replay windows, input and egress SSRF policy; apply quotas and redacted logs. Use bounded expressions and safe template sandbox. Retention and deletion must preserve required accounting/audit constraints while minimizing personal data.

Provide reproducible Compose development environment, production process definitions, TLS/reverse proxy guidance, database backup/restore drills, graceful worker shutdown, queue lag and readiness, scheduler heartbeat, delivery latency/failure metrics and external dead-man check. Scale workers horizontally; DB transactions and leases coordinate replicas. Use versioned migrations and rolling-compatible queue payloads. Define measured latency/throughput objectives after workload benchmarking rather than inventing performance claims.

## 6. API conventions

/api/v1 with JSON request/response, consistent machine-readable errors, cursor pagination for large histories, explicit permission scopes and rate limits. Core endpoints: /events, /alerts, /alerts/{id}/acknowledge, /alerts/{id}/resolve, /silences, /sources, /adapters, /rules, /rules/{id}/publish, /schedules, /providers, /destinations, /contacts, /groups, /on-call, /templates, /simulations, /deliveries, /reports, /api-keys and later billing endpoints. Routes illustrative; actual OpenAPI schema generated/maintained alongside implementation and tested against contract. UI shares application services. Inbound webhook endpoints have separate source credentials and do not accept caller-selected workspace identity.
