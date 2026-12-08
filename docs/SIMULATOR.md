# P4 rule simulator — initial read-only projection

Workspace owner/admin can open Simulator from the workspace page. Select a published rule family and optional immutable revision (default active), then select one input mode:
- canonical: canonical event JSON.
- source: raw JSON passed through the currently bound source adapter (or built-in transport mapping).
- historical: a stored receipt ID belonging to the selected rule's source in the same workspace; use the stored canonical event and adapter revision, not the current adapter.

The result includes source/rule enabled state, match trace, identity validity, outcome, nominal group-window anchor, branch decisions, destination/contact/group/on-call resolution, planned delivery time, optional fallback, retry budget, suppression/expiry outcomes and bounded channel-rendered previews. Optional acknowledgement offset and initial silence duration are in seconds from the simulation start. Historical projection anchors to the original receipt time; other modes use current UTC. Branch conditions use the opening event and simulated alert state. Each preview is limited to 2048 bytes and explicitly marked if truncated. No actual provider IDs, tokens, credentials or signed action links are generated.

The preview uses the existing canonical validator, adapter, condition evaluator, graph compiler, directory, template renderer and channel message formatter. It deliberately does not invoke live EvaluateEvent, DeliveryPlan, provider calls, queue operations or reservations. No alert, event, delivery, attempt, outbox, policy decision, identity or group rows are created. No credit usage. The selected rule and referenced configuration are workspace scoped; the API requires a dedicated simulator:run key scope. No-store response and 10 requests/minute throttle.

## API example

POST /api/v1/workspaces/WORKSPACE_ID/simulator with Authorization: Bearer <workspace API key> and Content-Type: application/json. Payload:

    {"rule_id":"RULE_ULID","mode":"historical","receipt_id":"RECEIPT_ULID","revision":1,"ack_after_seconds":30}

For canonical/source mode supply payload as a JSON-encoded string and omit receipt_id. An empty acknowledgement offset means never acknowledged. The response is a projection, not an acceptance receipt.

## Limitations

The single-event preview projects one event in an empty sandbox against a published revision. The additional replay mode below handles multiple receipts. Existing alert identity/watermark, storm history, runtime changes in directory/configuration, actual grouping of multiple alerts, queued provider reservations, retries/failover outcomes, actual receipts and full rescheduling after deferral are not simulated. A deferred step shows a lower-bound deferral time, not a guaranteed send time. Match/branch traces describe logical evaluation, not exact runtime short-circuit order. Monetary estimate is null (tariffs are future P5 work), not a claim that live delivery is free. Unsaved draft preview, complete historical runtime state reproduction and tariff-based cost estimation remain open. The additional marked live test and bounded replay are documented below. Existing explicitly authorized destination verification probes are separate from Simulator.

## Verification

Base main 6ade410. Targeted SQLite tests: two tests / 54 assertions. They cover branching, acknowledgement, silence, old revision, match rejection, invalid input, source normalization, historical receipt, key scopes, tenant/role isolation, absence of live provider calls or queue jobs and unchanged live tables. Larastan, TypeScript and Vite build passed. Full MariaDB/Redis evidence follows below.

Final MariaDB + Redis: 59 tests / 864 assertions, zero skips or failures. Pint 134 files, Larastan, TypeScript, Vite build and diff check passed. No external provider sends or production deployment. CI for the new commit remains unverified.


## Stateful historical replay

POST /api/v1/workspaces/{workspace}/simulator/replay with simulator:run, or use the Historical sandbox replay form. Supply rule_id, optional revision and receipt_ids (1–20 distinct ULIDs from that rule's source). Events are processed by stored received_at then ID, not arbitrary client order; occurred_at controls stale/watermark checks. The in-memory sandbox starts empty, uses one selected published revision and current destination/rotation configuration. It models correlation, deduplication, stale events, automatic and conditional recovery, expiry as the simulated receipt clock advances, storm suppression, and cancellation of nominal future notifications at closure. It returns receipt and generation traces, scheduled steps/decisions, and configured recovery destination IDs. The source being disabled today does not invalidate already accepted historical events. No production rows, queues, provider calls or credits are changed. This is not exact reconstruction of past worker timing, configuration versions, acknowledgement/silence actions, grouping across multiple generations, retry/fallback behavior or receipts. Expiry is projected at nominal expiry, not delayed scheduler execution. Recovery destination IDs are shown, not sent or fully re-rendered. Rendered historical message bodies are omitted from replay steps to bound response size.

## Explicit live test

From a canonical/source dry preview, choose one eligible non-truncated projected step and one verified destination. Live Test sends one marked notification immediately when provider/destination rate limits allow; it is not the entire rule schedule. The server requires selected published revision, step_key, destination_id, preview_sha256 and explicit confirm_send and confirm_cost_unknown flags. It reprojects the rule under the workspace lock and rejects changed rendered content. A historical receipt cannot be used for live mode. Actual external cost is unknown because tariff/ledger are not yet implemented. The user must authorize one real send with unknown external cost. API requires separate simulator:live scope (not granted to simulator:run keys). POST /simulator/live queues the durable test; GET /simulator/live/{id} returns scoped test status. UI can refresh state. A destination must have current verification; changed or unavailable provider configuration prevents claim. The existing durable destination-probe relay and queue workers handle leases and shared provider/destination/global managed limits. Test body/subject is marked [ALARMER TEST]; webhook wraps the projected JSON in an explicit simulation:true envelope with test_id. No signed interactive link, live alert or logical delivery is created. The fixture payload is encrypted at rest until claim and erased on claim, expiry or cancellation. Test submissions are audited. No retries of uncertain sends; a test expires after ten minutes if not claimed. A real destination may act on any webhook, even a marked one: choose an explicitly authorized test recipient. No real external test was performed by the development agent.

Targeted test: 45 assertions, verifying opening/dedup/recovery/stale/reopen, cancellation, no dry-run writes/sends, explicit confirmations, verified destination, preview hash, separate scope, rate limit, fake queued live test and status. Full MariaDB/Redis evidence follows.

Final MariaDB + Redis: 62 tests / 962 assertions, zero skips or failures. Pint 145 files, Larastan, TypeScript, Vite build and diff check passed. No external sends or production deployment.

Historical preview and replay reject receipts whose canonical content was removed by explicit workspace retention (HTTP 410 content_expired). Receipt metadata and deduplication are preserved. No fabricated replay input.
