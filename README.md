# Alarmer

A modular, scalable, self-hosted alert management and notification platform built with Laravel, designed for eventual SaaS deployment.

Alarmer receives alerts from external sources or schedules, normalizes them, evaluates user-defined policies and delivers notifications reliably. It is not a monitoring platform or general-purpose automation engine.

## Project status

P0 foundation is complete and verified. See [installation](docs/INSTALL.md) and [verification status](docs/FOUNDATION-STATUS.md). P1 is complete and verified locally against MariaDB and Redis: event ingestion, versioned adapters, typed routing rules, alert correlation/recovery, durable delivery, Telegram/email/webhook drivers and basic UI/API. See [P1 verification and usage](docs/P1-STATUS.md). P2 implementation covers scheduled sources, advanced policy graphs, grouping, maintenance, recovery, failover, template library, form/visual/JSON builders and rollback. See [P2 status and evidence](docs/P2-STATUS.md). Independent concurrent worker/scheduler verification and Chromium graph-builder interaction passed.

## Development documentation

- [AGENTS.md](AGENTS.md) — mandatory instructions for coding agents
- [Product plan](docs/PLAN.md) — scope, requirements and acceptance criteria
- [Architecture](docs/ARCHITECTURE.md) — domain, modules, infrastructure and security
- [Alert contract](docs/ALERT-CONTRACT.md) — normalized event schema and processing semantics
- [Development roadmap](docs/ROADMAP.md) — implementation sequence and gates

Start with `AGENTS.md` and the roadmap before implementing features.

P3 supported communications are implemented. The initial [outbound channel drivers and gateway contract](docs/CHANNELS.md) add Bale and authenticated HTTPS gateway drivers for SMS, voice call and push. No live provider delivery has been verified.

[Shared provider instances](docs/PROVIDERS.md) support reusable encrypted bot/gateway credentials, rotation, pause/resume, shared rate limits and an isolated gateway queue.

[Inbound channels and manual events](docs/INBOUND.md) support authenticated email, Telegram, Bale and SMS relay envelopes, custom adapters and role-scoped manual firing/recovery from the workspace UI.

[P3 status](docs/P3-STATUS.md): directory recipients, on-call calendar, explicit verification test sends, signed acknowledgement links, gateway receipts and native Telegram inbound webhooks. Native email/Bale/SMS connectors and remaining provider management are not yet closed.

P4 developer API supports 97 documented operations. See [scopes and examples](docs/DEVELOPER-API.md) and [OpenAPI contract](docs/openapi.json).

[Rule simulator](docs/SIMULATOR.md) previews published rule revisions using canonical JSON, source payloads or stored receipts, without sending or writing alert state.

[Reports and retention](docs/REPORTING.md) and [operational runbook](docs/OPERATIONS.md) add workspace analytics, CSV/history, raw retention, scheduler heartbeat and local metrics.

[Operational test evidence](docs/OPERATIONS-TESTS.md) records independent concurrency, a killed worker with unknown-outcome recovery, bounded load measurement and a SQL restore drill.

Simulator supports bounded stateful receipt replay and a separately authorized marked live test to a verified destination (cost unknown until tariffs exist). See docs/SIMULATOR.md.

[P4 status and evidence](docs/P4-STATUS.md): P4 implementation and local acceptance complete, including content retention, daily snapshots, browser, concurrency and HTTP verification. Production qualification is tracked separately.
