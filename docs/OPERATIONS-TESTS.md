# Operational tests — 2026-12-08

Base main eb39e90. Isolated Netherlands development server, PHP 8.3.6, MariaDB 10.11 and Redis 7 using private Unix sockets. No external provider sends or production changes. tests/Integration/concurrency.php refuses to run unless ALARMER_CONCURRENCY_TEST=1, APP_ENV=testing, DB_CONNECTION=mysql, DB_DATABASE=alarmer_test, no DB_URL, and empty installation and queues. Use fresh disposable services, a test-only APP_KEY and a unique Redis prefix. The script creates fixture data; do not run it against production. The workflow now runs this harness after the integration suite in disposable CI infrastructure.

## Independent concurrency and crash recovery

Two independent PHP processes raced each scheduler, outbox relay, ingestion queue worker, policy relay, delivery relay/worker and expiry sweep. A duplicate NormalizeEvent and SendDelivery job was explicitly inserted in real Redis before the competing worker pair. Exactly one schedule occurrence, event, alert, policy decision, logical delivery, attempt, fake provider call and expiry transition resulted. This fulfills the previously unverified independent-process part of P2.

A separate real queue worker was terminated by SIGKILL inside a fake provider after recording the simulated external call. The sending lease was then explicitly moved to the past to exercise recovery without waiting 120 seconds. A new worker classified the attempt/delivery as unknown and did not repeat the fake provider call. No live provider credentials were used. This is a crash/recovery test, not a proof of exactly-once behavior on external systems.

## Bounded ingestion benchmark

100 distinct native events, one workspace, one simple rule and one destination. AcceptEvent invoked synchronously and the durable outbox subsequently evaluated with the sync queue (no HTTP, TLS, Redis scheduling overhead or real notification I/O in this benchmark). Wall-clock measured with hrtime:
- Accept: 0.368 s, 272.1 events/s.
- Normalize/evaluate and create logical deliveries: 0.913 s, 109.6 events/s.

No duplicate events or logical deliveries; final fixture counts were 102 events, 102 alerts and 102 deliveries, including the two race/crash fixtures. These numbers are a measured local sample, not sustained maximum capacity, HTTP performance, actual delivery throughput or an SLA. Provider and destination limits, rule complexity, database contention and queue/scheduler batch sizes constrain actual capacity. Load saturation, multi-tenant fairness, extended concurrency and latency distribution remain unverified.

## SQL backup/restore

On the disposable MariaDB instance, mariadb-dump --single-transaction alarmer_test created a SQL dump, imported into a distinct alarmer_restore database with the same charset. Counts matched 102 ingress events, 102 alerts and 102 deliveries. No real workers ran against the restored DB. This verifies logical dump/import and these row counts, not full production cutover, encrypted-secret recovery, Redis restoration or disaster-recovery RTO. See OPERATIONS.md.

## Other checks

P4 prior full MariaDB/Redis suite: 61 tests / 917 assertions, zero skips. Existing tests cover tenant isolation, RBAC, callback replay, validation, SSRF guards, credential redaction and duplicate/lost jobs. This harness adds independent-process and killed-worker evidence. GitHub CI for this new commit is pending. Release security assessment, browser end-to-end testing, sustained load and production deployment remain open.
