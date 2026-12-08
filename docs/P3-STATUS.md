# P3 communications and contacts - implementation evidence

## Contacts and routing
Owner/admin manages contacts, groups and ordered on-call rotations. Contacts reference existing workspace destinations. Each entry has at most ten ordered members; groups deduplicate destination IDs. A contact may require verified endpoints. Rotations use a fixed duration (60 seconds to 30 days), UTC start instant and ordered members. Timezone is for calendar display, not local-wall-time recurrence. Nonoverlapping explicit overrides take precedence. The next-seven-day calendar is capped at 100 intervals.

A notification node chooses destinations or recipient {kind: contact/group/rotation, id}. The planner selects the on-call contact at the nominal due time using the configuration at alert planning time; destinations are snapshotted. Subsequent edits do not change already planned sends. A directory step expands to at most ten enabled destinations; larger or empty expansions record policy.recipient_unavailable without sending. Direct fallback and recovery notifications retain explicit destination lists. The graph builder and JSON view edit the same document. No deletion of directory entries yet.

## Explicit live test and endpoint verification
Owner/admin must explicitly authorize a test send (may incur costs). A durable queued probe uses existing provider transport and destination/provider rate limits. It sends a generated eight-digit code, expires after ten minutes, locks after five failed checks and cannot be replayed after success. The code is encrypted before sending, HMAC-protected for verification and removed from the stored challenge once used/expired. Job arguments contain IDs only. Provider acceptance is not receipt; an authorized user enters the received code. Verification proves access to the configured endpoint, not personal identity. Shared-provider credential rotation invalidates revision-bound verification. A strict contact can exclude unverified endpoints. A probe cannot create alerts or delivery rows or retry an uncertain provider outcome. Probes are relayed every ten seconds using the existing delivery queues.

## Interactive actions
A notification can opt into interactive=true with acknowledge roles configured on its pinned revision. Single-alert Telegram/Bale/email firing deliveries include an expiring (24 hour) signed acknowledgement URL. Login, CSRF-protected POST and current workspace role checks are mandatory. GET only displays confirmation. Successful nonces are stored and replay returns conflict. Link expiry and tampering are rejected. Multi-member group and recovery deliveries do not include interactive links. Native bot callbacks and additional actions are future extensions. Configure public HTTPS APP_URL.

## Gateway receipts
Issue a dedicated receipt token for a shared SMS/Call/Push instance from Providers. POST /api/v1/provider-receipts/{provider} with Authorization: Bearer and JSON event_id, delivery_id (logical ID or group batch key), provider_id (accepted provider request ID) and state (delivered or failed). A matching accepted attempt in the same instance is required. Identical event replay is idempotent, changed content or contradictory terminal states return conflict. Early receipts may be retried after acceptance is recorded. Receipts annotate attempts and timeline; acceptance, retry and failover are not retroactively changed. Rotation invalidates old token. Gateways authenticate and normalize their underlying provider callbacks.

## Evidence (2026-12-08)
Base main eeee717. Isolated Netherlands server. MariaDB + Redis: 53 tests / 707 assertions, no skips. Pint: 127 files passed. Larastan, frontend graph test, TypeScript, Vite build and diff check passed. Tests include contact/group/rotation selection, override overlap rejection, directory isolation, explicit probe authorization and rate limit, challenge replay prevention and verified-only routing, receipt authentication/instance scope/replay/conflict, signed link permission/tamper/expiry/replay, and native Telegram secret-token and deduplication. No live external messages/calls or production deployment. Latest GitHub CI not verified.

All five P3 implementation checklist items are complete for the supported contracts. See final verification below.


## Final implementation and verification

Added installation-managed provider catalog, version refresh, shared global rate reservation, named SMTP profiles, safe destination reassignment, and deployable email MTA/Bale polling/SMS gateway relay. See PROVIDERS.md and INBOUND.md.

On the isolated Netherlands server: MariaDB + Redis 56 PHP tests / 736 assertions, zero skips or failures; 5 Python relay tests; frontend graph test; Pint 130 files; Larastan, TypeScript, Vite build and diff check passed. The real Redis gateway-worker isolation test uses a fake outbound provider. All seven outbound driver contracts and callback replay/permission checks passed. Latest GitHub CI not yet verified.

Implementation status: P3 complete for supported integrations. Live provider acceptance remains conditional on actual credentials and explicit authorization. No external email, SMS, calls or bot messages sent; no real MTA/Bale/SMS gateway installed; vendor-specific proprietary adapters and direct IMAP/POP polling are outside the implemented relay contract. Production load benchmarking and independent P2 concurrent worker acceptance remain open. No production deployment.
