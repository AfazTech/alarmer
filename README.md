# Alarmer

A modular, scalable, self-hosted alert management and notification platform built with Laravel, designed for eventual SaaS deployment.

Alarmer receives alerts from external sources or schedules, normalizes them, evaluates user-defined policies and delivers notifications reliably. It is not a monitoring platform or general-purpose automation engine.

## Project status

P0 foundation is complete and verified. See [installation](docs/INSTALL.md) and [verification status](docs/FOUNDATION-STATUS.md). P1 is complete and verified locally against MariaDB and Redis: event ingestion, versioned adapters, typed routing rules, alert correlation/recovery, durable delivery, Telegram/email/webhook drivers and basic UI/API. See [P1 verification and usage](docs/P1-STATUS.md). P2 is in progress: [scheduled sources](docs/SCHEDULING.md) support cron, interval and one-time reminders. [Linear policy execution](docs/POLICY.md) supports delayed notifications, bounded repeats, timed escalation, acknowledgement and per-alert silence. [Policy controls](docs/POLICY-CONTROLS.md) add maintenance, conditional resolution, expiry, priority, storm suppression and definitive-failure fallback. Advanced policy execution remains in progress. This is not a production-ready public SaaS release.

## Development documentation

- [AGENTS.md](AGENTS.md) — mandatory instructions for coding agents
- [Product plan](docs/PLAN.md) — scope, requirements and acceptance criteria
- [Architecture](docs/ARCHITECTURE.md) — domain, modules, infrastructure and security
- [Alert contract](docs/ALERT-CONTRACT.md) — normalized event schema and processing semantics
- [Development roadmap](docs/ROADMAP.md) — implementation sequence and gates

Start with `AGENTS.md` and the roadmap before implementing features.
