# P2 policy controls

The pinned rule revision accepts optional top-level priority (integer 0–100), storm (max_alerts 1–10000, window_seconds 10–86400), and resolve.conditional (the same typed event condition as match), resolve.expires_after_seconds (1–604800). Existing rules are unchanged by default.

Conditional resolution checks a newer event of the same correlation identity against the pinned expression, independently of firing/recovery status. Expiry is anchored to opening and is enforced by the scheduled sweep and before provider claims; pending deliveries are cancelled, identity is released and timeline records expiry. A stale event cannot reopen a closed generation. No in-flight provider call can be unsent.

Storm control limits the number of nonsuppressed alert generations per rule in a sliding creation-time window. Suppressed generations retain identity, history, state and resolution but create no deliveries. This is intentionally a suppression policy, not automatic deferred sending. Higher priority due work is selected first by the relay; this does not preempt already queued or in-flight work. Per-destination minimum intervals still apply.

A notification node may specify one fallback destination ID distinct from its primary destinations. On definitive permanent failure or exhausted retry budget, the worker creates a separate durable fallback logical delivery in the same transaction. Each failed primary has its own fallback; fallback uses the same retry limits and stop flags. Unknown outcomes and cancellations do not activate fallback. No chained fallback or automatic retries of ambiguous results. Disable a destination to cancel future claims. Acknowledgement and recovery continue to stop applicable work.

Workspace owners/admins can create and toggle maintenance windows in the Alerts page, using offset-qualified start/end timestamps. Overlapping enabled windows defer eligible sends until the latest currently active end; each worker rechecks at claim time. Steps with respect_silence=false bypass both per-alert silence and maintenance. Disabling a window releases pending leases for re-evaluation. History and ingestion are unaffected.

## Evidence

Based on main 07e0b15, tested on an isolated Netherlands development environment. SQLite: 35 tests / 370 assertions, 3 intentional integration skips. MariaDB + Redis: 35 tests / 395 assertions, no skips. Pint 90 files passed; Larastan passed; TypeScript and Vite production build passed. Tests include conditional resolution, expiry, storm history, maintenance suppression and release, fallback on permanent failure, no fallback on unknown outcome, and configured priority. Actual external sends were not attempted. The new GitHub CI revision is not yet verified.

Grouping, graph branching, builders and templates were added in the subsequent [P2 increment](P2-STATUS.md). Independent concurrent scheduler/worker acceptance is still open.
