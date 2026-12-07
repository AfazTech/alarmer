# P2 linear timed policy and alert actions

Historical increment. The later [P2 implementation and evidence](P2-STATUS.md) supersedes limitations documented below (including branching, grouping, templates and recovery).

This increment adds a bounded, single-path graph to the existing rule contract without changing the existing P1 JSON format. It is not the complete P2 graph engine. Existing published revisions and already queued deliveries remain compatible.

## Graph and timing

Use the existing JSON rule editor. Example nodes (destination IDs are placeholders):

```json
[
  {"id":"notify","kind":"notification","destinations":["TELEGRAM_ID"],"next":"wait"},
  {"id":"wait","kind":"delay","seconds":300,"next":"escalate"},
  {"id":"escalate","kind":"notification","destinations":["WEBHOOK_ID"],"stop_on_ack":true,"repeat":{"count":3,"interval_seconds":60},"next":"end"},
  {"id":"end","kind":"finish"}
]
```

Set entry to notify and optionally add this top-level field:

```json
{"actions":{"acknowledge":["owner","admin","operator"],"silence":["owner","admin"]}}
```

The graph is compiled at alert opening into durable due deliveries. Timing is relative to opening, not confirmation of a previous provider send. The example sends immediately, then after 5, 6 and 7 minutes unless acknowledged or resolved. Delay nodes can occur before the first send. Repeat count includes the first send; following nodes are scheduled after the final repeat's nominal time. A delayed or failed provider does not shift the nominal timing of subsequent steps. Retry remains independent and uses the same delivery ID. No external send occurs during graph validation.

Limits: 2–24 nodes, 1–10 destinations per notification, 2–20 occurrences for explicit repeat, at most 100 logical sends per alert and maximum nominal duration of seven days. Reject cycles, dangling references, unreachable nodes, unknown node fields, invalid destinations and unknown action roles. Destination ownership is validated on publish. Condition branching and outcome-dependent execution are not yet supported; unsupported graphs are rejected, never silently rewritten.

## Acknowledgement and silence

Actions are allowed only to the roles selected in the pinned rule revision; no action permission is implied for older revisions. The viewer role is never allowed. Acknowledge records actor/time once, keeps the alert active and cancels pending steps with stop_on_ack=true. It does not cancel other steps. A retryable outcome finishing after acknowledgement also respects this stop flag. Resolve continues to cancel all pending sends.

Silence is per active alert, for 1–10,080 minutes. By default all notification steps respect silence; a rule may explicitly set respect_silence=false on a step. Due sends respecting silence are deferred using their lease, retaining their original due time. Removing silence makes overdue eligible work available again; expiry also releases it. New attempts recheck the current alert state under the workspace lock before provider I/O. Silence does not erase events or pause ingestion, and neither acknowledgement nor silence can unsend work already claimed by a worker. Multiple overdue repeated sends can become eligible together, subject to destination rate limits. Coalescing and workspace maintenance policies are future work.

The alert detail page exposes actions and logical step keys/due dates. The existing read API includes acknowledgement, silence and step metadata. Mutations are currently authenticated web actions only; scoped write API and channel callbacks are future work.

## Migration and durability

Run migrations before starting the new code. The logical uniqueness key is now workspace, alert, destination and step key; existing rows receive notify:0. Distinct repeated steps have distinct idempotency IDs, while retry attempts reuse their existing delivery ID. The migration down operation intentionally cannot recreate the old unique constraint if distinct repeated sends to one destination exist; take a backup and use a planned rollback strategy. No destructive data cleanup is performed.

## Verification

Base main 4218f80; isolated Netherlands development environment, PHP 8.3.6.
- composer test: 32 tests, 331 assertions, 3 intentional integration skips.
- vendor/bin/phpunit -c phpunit.mariadb.xml: 32 tests, 356 assertions, no skips; real isolated MariaDB and Redis.
- composer lint: 87 files passed; composer analyse: no errors.
- npm run typecheck and npm run build: passed.
- New scenarios exercise fake-clock delay, escalation and repeat cancellation on acknowledgement, viewer denial, repeated acknowledgement idempotency, selective silence and manual removal, graph cycle/unreachable node rejection and bounded repeat validation.
- Previous scheduler CI passed. CI on the newly pushed revision is not yet verified. No production deployment or real provider sends.

Remaining P2 work includes grouping preserving member identities, maintenance windows, expiry and conditional resolution, general branching and outcome-dependent failover, priority/storm controls, form and visual builders with lossless round-trip, rollback, templates and independent concurrent scheduler/worker acceptance tests. The roadmap's second item remains unchecked.
