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

This increment projects one event in an empty sandbox against a published revision. Historical receipt preview is not a stateful replay of multiple events. Existing alert identity/watermark, storm history, runtime changes in directory/configuration, actual grouping of multiple alerts, queued provider reservations, retries/failover outcomes, actual receipts and full rescheduling after deferral are not simulated. A deferred step shows a lower-bound deferral time, not a guaranteed send time. Match/branch traces describe logical evaluation, not exact runtime short-circuit order. Monetary estimate is null (tariffs are future P5 work), not a claim that live delivery is free. Rule-level live test, unsaved draft preview, multi-event historical sandbox replay and full cost estimation remain open. Existing explicitly authorized destination verification probes are separate from Simulator.

## Verification

Base main 6ade410. Targeted SQLite tests: two tests / 54 assertions. They cover branching, acknowledgement, silence, old revision, match rejection, invalid input, source normalization, historical receipt, key scopes, tenant/role isolation, absence of live provider calls or queue jobs and unchanged live tables. Larastan, TypeScript and Vite build passed. Full MariaDB/Redis evidence follows below.

Final MariaDB + Redis: 59 tests / 864 assertions, zero skips or failures. Pint 134 files, Larastan, TypeScript, Vite build and diff check passed. No external provider sends or production deployment. CI for the new commit remains unverified.
