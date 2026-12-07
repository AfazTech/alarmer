# Alarmer

A modular, scalable, self-hosted alert management and notification platform built with Laravel, designed for eventual SaaS deployment.

Alarmer receives alerts from external sources or schedules, normalizes them, evaluates user-defined policies and delivers notifications reliably. It is not a monitoring platform or general-purpose automation engine.

## Project status

P0 foundation is complete and verified on the development branch. See [installation](docs/INSTALL.md) and [verification status](docs/FOUNDATION-STATUS.md). P1 alert ingestion and processing is the next development phase.

## Development documentation

- [AGENTS.md](AGENTS.md) — mandatory instructions for coding agents
- [Product plan](docs/PLAN.md) — scope, requirements and acceptance criteria
- [Architecture](docs/ARCHITECTURE.md) — domain, modules, infrastructure and security
- [Alert contract](docs/ALERT-CONTRACT.md) — normalized event schema and processing semantics
- [Development roadmap](docs/ROADMAP.md) — implementation sequence and gates

Start with `AGENTS.md` and the roadmap before implementing features.
