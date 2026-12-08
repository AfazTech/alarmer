# P3 shared provider instances

Workspace owners/admins can create reusable Telegram, Bale, SMS, voice-call and push provider instances. Each instance has its channel, encrypted credentials, enabled state, monotonically increasing credential revision and shared minimum interval (1-3600 seconds). Select a same-channel enabled instance when creating a destination, or retain the existing separate-credential mode. Shared destinations store only their encrypted target; no credential duplication. Existing destinations remain compatible and unchanged. Email remains installation-managed SMTP; plain HTTPS webhook remains per-destination. Managed provider catalog, reusable SMTP instances and reassignment of existing destinations are not implemented yet.

## Operations

Alerts > Shared providers: create, rename, change interval, pause/resume and replace credentials. The credential is never returned by the UI or recorded in audit details. Gateway rotation requires the endpoint and bearer token again. Rotation does not change the rate-limit reservation or destination bindings. New claims use the current encrypted credential snapshot; already claimed/in-flight requests may use the previous credential. Attempts record the provider instance ID and credential revision without retaining old credentials. External provider message IDs remain separate. Provider deletion is not supported.

The worker reserves the provider-wide interval under the existing workspace transaction lock, in addition to the destination interval. A grouped provider call consumes one slot. A paused provider defers a due send for up to 60 seconds per relay evaluation; no attempt is consumed. The due time is preserved, and recovery/expiry/acknowledgement can still cancel work. Resuming does not reset unrelated maintenance or retry leases. Changing the interval applies to subsequent reservations; it does not retroactively revoke a reserved slot. Provider limits apply per workspace instance, not across separately configured instances or external accounts.

SMS, Call and Push are routed to delivery-gateway with a dedicated Horizon supervisor (two processes configured); the other channels retain delivery. There are no new dependencies. Queue isolation is by workload, not separate Redis infrastructure or per-tenant workers. Restart Horizon following migration. The diagnostics page identifies paused shared providers and the latest delivery state, not live connectivity.

## Verification

Base main 4c1895f. Isolated Netherlands server, PHP 8.3.6. SQLite: 45 tests / 509 assertions, three intentional infrastructure skips. MariaDB + Redis: 45 tests / 534 assertions, no skips. Pint: 110 files passed. Larastan, frontend graph unit test, TypeScript, Vite build and diff check passed. Tests verify shared credential encryption, one shared interval across two destinations, no attempt during pause, rotation and recorded credential revisions, configuration changes, workspace/channel isolation and viewer denial, and gateway queue selection with a fake queue. Independent live gateway-worker/load tests and external sends were not performed. No production deployment. CI on the newly pushed revision remains to be verified.

The P3 provider management checklist remains partial; other inbound, contact, on-call and callback features remain open.
