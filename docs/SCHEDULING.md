# P2 scheduled sources

Owner/admin can open Workspaces > Schedules, create a named reminder and select its scheduling method, IANA timezone, missed-run policy, title, optional message and severity. A dedicated internal source is created atomically. Use that source in a routing rule (match type schedule.reminder; use external_alert_id as identity for independent reminders). Source token rotation and generic source toggle are disallowed for internal sources. Pause/resume schedules from their own page. Viewers can inspect schedules and occurrence history but not change configuration. Once completed, a one-time schedule cannot be resumed; create a new schedule.

## Timing semantics

- Interval: 60 to 31,536,000 seconds, anchored at creation time (UTC seconds); no drift from delayed worker execution.
- Cron: five-field expression using the locked CronExpression library already supplied by Laravel. Calendar times use the chosen IANA timezone; a nonexistent local wall time during a spring-forward gap is skipped. A repeated local time during a fall-back fold runs only at its earlier UTC instant. The cron calculation separates wall-clock candidates from actual timezone offsets. 
- One-time: a future RFC3339 timestamp with explicit offset, stored as UTC. The IANA timezone is descriptive for intervals and one-time timestamps.
- Catch-up: process one outstanding occurrence per schedule per relay invocation, in chronological order; the next invocation resumes at the stored due time. Skip: when the oldest pending occurrence is at least 60 seconds late, record a skipped marker for it and advance beyond now, dropping the intervening backlog. Interval skip retains the original phase. A skipped one-time schedule is completed. Pausing preserves the stored due time; the same missed-run policy applies after resuming.
- The scheduler runs every ten seconds (not a hard realtime timer), scans at most 100 due schedules per invocation. Backlog fairness, quota controls, arbitrary editing and configurable lateness threshold are future work.

## Durability and isolation

Database UTC due times are authoritative. The relay takes a workspace and schedule row lock, rechecks due/enabled state, creates a canonical event with deterministic event_id and external_alert_id derived from schedule ID and scheduled UTC instant, persists the ingress/outbox, records the occurrence under a unique workspace/schedule/instant key and advances next_at in one transaction. Failure rolls back the full occurrence; a retry uses the same identity. The internal ingestion entrypoint is not exposed over HTTP. Existing native/webhook authentication and deduplication semantics are preserved. The scheduler does not contact notification providers; normal rule evaluation and durable delivery handle the event afterward.

Scheduled reminders are independent alert generations when the rule uses external_alert_id; rules may intentionally select a different stable identity. Reminder expiration, acknowledgement, suppression, escalation and policy graph execution are subsequent P2 increments.

## Verification (2026-12-07)

Base: main 8b3be9a. Isolated Netherlands development server, PHP 8.3.6. 
- composer test: 29 tests / 295 assertions, 3 intentional integration skips.
- vendor/bin/phpunit -c phpunit.mariadb.xml: 29 tests / 320 assertions, no skips, isolated MariaDB and Redis.
- composer lint: 84 files passed; composer analyse: no errors.
- npm run typecheck and npm run build: passed.
- New tests cover interval catch-up, stable occurrence identities, repeated relay invocation, skip/anchor, one-time completion, cron timezone and both DST transitions, scheduled source routing into a durable delivery, invalid input and workspace isolation.
- Previous P1 CI passed. GitHub [CI run 47892019863](https://github.com/AfazTech/alarmer/actions/runs/47892019863) passed on commit 4218f80. No live notification sends or production changes. Independent multiprocess scheduler race/load and hard-crash tests remain for the P2 phase gate; database locks/unique constraints and repeated invocation tests establish the initial implementation, not a measured concurrency guarantee.
