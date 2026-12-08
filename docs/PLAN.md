# Alarmer — product plan

Status: agreed product direction, foundation and P1 complete; P2 implementation complete, acceptance pending; P3 complete for supported integrations; P4 in progress. Technical defaults are proposals governed by AGENTS.md. Initial deployment is personal/self-hosted; public SaaS readiness is an architectural constraint, not a demand to launch billing immediately.

## 1. Product boundary

A central alerting system that receives external alerts or generates scheduled reminders, standardizes data, applies user-configured rules and reliably sends notifications. Integrate with Zabbix, Grafana, Observium and arbitrary applications through APIs, webhooks and adapters. Do not recreate monitoring products: no direct infrastructure monitoring, syslog, SNMP traps, topology discovery or generic automation. Webhook deliveries communicate alerts; they are not arbitrary workflow execution.

## 2. Functional requirements

| Area | Requirements |
| --- | --- |
| Sources | Native API, webhook, email, Telegram, Bale and SMS where providers support inbound; manual creation; scheduled source. Transport instances are configurable independently. |
| Adapters | Canonical versioned schema; native, built-in and custom mappings; extraction, defaults, type conversion, conditional/value mapping, JSONPath, bounded regex, validation, test/preview and import/export. |
| Scheduling | Cron expressions, intervals, one-time dates; time zones, calendars, quiet hours, pause/resume, missed-run and DST policies. Both source triggers and scheduled delivery steps. |
| Rules | Multiple sources; nested AND/OR/NOT, typed comparisons, filtering, routing, grouping, deduplication, delayed and conditional steps, escalation, reminders, repeat limits and cancellation. User configures conditions, recipients, timing, channels, templates and failure behavior. |
| Builders | Form builder and visual node builder on one shared graph and validator; advanced-only graphs remain intact and visibly identified in simple mode. Draft, preview, publish, history and rollback. |
| Channels | SMS, phone call, webhook, email, Telegram, Bale and push notification. Provider capabilities, transport details and delivery statuses are explicit. |
| Providers | Personal credentials or Alarmer-managed providers (hybrid). Multiple instances, per-instance config, enable/disable, test, health, limits, timeout, retry, failover and isolated worker processing. |
| Contacts | Reusable contacts, verified endpoints, groups, on-call schedules, rotation, substitutions, holidays and time zones. Choose recipients dynamically from policies. |
| Templates | Inline per-rule and reusable template library; channel-specific rendering, custom fields, conditions, bounded loops, time formatting, test and preview. |
| Alert lifecycle | Active/resolved/expired lifecycle, acknowledgement and silence independent; manual, automatic source recovery and user-defined conditional resolution. Resolution cancels pending reminders/escalations; recovery notification is configurable. |
| Interaction | Authorized Acknowledge, Resolve, Silence and details actions via supported channels; selectable actions and eligible actors per rule. Unsupported channels offer secure links where appropriate. |
| Reliability | User-defined retries, backoff, fallback providers/channels, delivery tracking, circuit breakers, quotas and alert storm protection. |
| Simulation | Dry run, live test with explicit confirmation and cost preview, historical replay in sandbox, condition trace, recipients, schedule, estimated cost and error details. |
| Developer API | Versioned REST API for all authorized application features; scoped API keys, OpenAPI documentation, examples, rate limits, pagination and idempotency. |
| Reporting | Alert timeline, input/normalization/rule decisions, acknowledgement/resolution actors, delivery attempts, errors, credit usage, provider metrics, MTTA/MTTR and retention settings. |
| SaaS readiness | Workspaces, members, RBAC, optional registration, usage limits, managed services, credit ledger, wallet, plans/subscriptions and payment integration. Feature gated until ready. |

## 3. User experience

Workspace sidebar: Overview; Alerts (active, acknowledged, resolved, silenced filters); Sources; Adapters; Rules; Schedules; Destinations; Providers; Contacts & Groups; On-Call; Templates; Simulator; Delivery History; Reports; Developer/API Keys; Settings. Admin-only: system modules and health, queue operations, workspace management, global providers, quotas, billing/payment configuration, audit and retention.

Rule creation flow: choose source/schedule → map or select standard input → configure conditions and correlation identity → configure channels and recipients → configure timing, repeat, retry, fallback, resolve and interaction policies → choose templates → simulate → publish. Users can use the form for supported simple flows or the visual editor for complex branching; no lost settings.

Example: receive a critical BGP alert; immediately send Telegram and Bale; if not acknowledged after five minutes send SMS; after ten minutes call the on-call engineer; repeat every fifteen minutes until the configured stop condition. This is an example, never mandatory behavior.

## 4. Commercial model

Start with local owner setup and personal providers. Public registration disabled by default; workspaces already isolated. Later enable verified registration, managed provider catalogue, credit purchase and usage limits. Workspace membership and billing ownership are separate from contact recipients. Personal providers do not incur managed-provider charges unless a documented platform fee applies. Managed providers use a versioned tariff, estimate/reserve/settle/release flow, append-only ledger, audit and reconciliation. Payment providers, currency, tariff amounts and tax policies are intentionally undecided. Do not expose public mode until tenant isolation, abuse prevention, billing and privacy gates pass.

## 5. Acceptance scenarios

- Receive both native and mapped external events, with validation and identical canonical semantics; repeated request ID does not create duplicate events.
- Receive distinct occurrences with the same configured alert identity and update one active alert; grouping and suppression follow user policy.
- Define a scheduled reminder without an external source, run exactly one logical occurrence despite multiple scheduler instances, and send through selected providers.
- Execute the BGP example above, acknowledge using an authorized bot action, stop acknowledgement-based escalation; resolve and cancel applicable pending actions.
- Simulate the same rule with no external sends or credit consumption; live test is explicitly authorized and clearly marked.
- Fail a Telegram provider, apply retry policy, then fallback to Bale/SMS as configured; maintain full attempt trace and avoid uncontrolled duplicate charges.
- Create two workspaces and verify members, tokens, workers and callbacks cannot access the other workspace.
- View accurate history, delivery outcomes, costs and reports; replay older events without modifying production state.
- Add a new internal provider module with its own config schema and capabilities without changing core policy execution.
