# Developer API v1 - first P4 increment

Create a key in Workspace > API keys. Keys belong to one workspace and an owner/admin, expire, and can be revoked. Existing keys do not gain additional scopes. Requests use Authorization: Bearer <key> and Accept: application/json. Mutations also use Content-Type: application/json. HTTPS is required in deployment. Write requests recheck the key and membership inside the workspace transaction. Keep credentials outside logs and source control.

Base /api/v1/workspaces/{workspace}. The following GET resources support list and detail: sources (sources:read), events (events:read), rules (rules:read), destinations, providers, schedules, contacts, groups, rotations, templates (configuration:read). Lists use page and per_page (1-100, default 25) and Laravel paginator data/total/current_page/last_page/links. Inventory is metadata only; no raw events, encrypted credentials or token hashes. GET rules/{rule}/versions returns paginated immutable definitions. Existing GET workspace, alerts and alerts/{alert} retain their response shapes; alerts list accepts state and per_page.

Write operations:
- POST sources (sources:write): name, transport; 201 with ID, transport and one-time source token (null for manual). Source tokens are separate from workspace API keys.
- POST sources/{source}/manual (events:write): the same manual event fields as the UI; 202 for new receipt, 200 for identical replay, 409 for conflicting content. The key owner is recorded as actor. This is live ingress, not a simulator.
- POST rules (rules:write): name, definition JSON object, optional rule_id to publish a new immutable revision. Returns 201 with family ID and active revision. Same validation and workspace ownership checks as the UI.
- POST alerts/{alert}/actions/{action} (alerts:write): resolve, acknowledge, silence (requires minutes 1-10080), unsilence. Returns current action-related alert state; pinned rule permission still applies. Acknowledge/resolve are idempotent on eligible states; a repeated silence resets the duration. Source creation and rule publication are not idempotent; avoid blind retry after an ambiguous response.

Examples (substitute IDs and set ALARMER_URL and ALARMER_KEY in the environment):

    curl -fsS -H "Authorization: Bearer $ALARMER_KEY" "$ALARMER_URL/api/v1/workspaces/WORKSPACE_ID/sources?per_page=10"
    curl -fsS -X POST -H "Authorization: Bearer $ALARMER_KEY" -H 'Content-Type: application/json' -d '{"minutes":30}' "$ALARMER_URL/api/v1/workspaces/WORKSPACE_ID/alerts/ALERT_ID/actions/silence"

Error responses preserve the existing Laravel JSON message and validation errors structure. 401 invalid/expired/revoked key; 403 wrong workspace/scope/role; 404 missing resource; 409 conflict; 422 validation failure; 429 rate limit. All new routes are throttled at 60 requests/minute under existing Laravel middleware. No raw provider configuration is returned. OpenAPI now covers the supported workspace management, provider receipts and ingress endpoints. Stable machine-readable error codes are implemented. Idempotency keys for non-idempotent configuration writes remain subsequent work. Rule definitions may contain user-configured content; scope rule read access accordingly.

Verification: targeted feature test passed (74 assertions); Pint 132 files, Larastan, TypeScript and Vite build passed. P3 main 191e788 CI passed. See ROADMAP.md for remaining P4 work.

Final MariaDB + Redis: 57 tests / 810 assertions, no skips. CI for this revision is pending. No production deployment.

POST /api/v1/workspaces/{workspace}/simulator requires simulator:run. See [simulator input and limits](SIMULATOR.md). It is a read-only projection, not a live action. Existing keys do not gain this scope automatically.


## Management API

All paths below are relative to /api/v1/workspaces/{workspace}. Use Authorization: Bearer <workspace API key>, Accept: application/json and JSON request bodies. See openapi.json for request fields and response status codes.

- configuration:read: inventory/detail, provider-catalog, adapter/template versions and preview.
- configuration:write: create adapters, templates, destinations, providers, schedules, contacts, groups, rotations and maintenance; update directory, provider settings, rotation overrides and provider assignment; rotate provider credentials and receipt tokens.
- sources:write: create, rotate, bind adapter (version null unbinds), set enabled.
- rules:write: publish, rollback by publishing a new revision, set enabled.
- simulator:live: destination verification probe and verification; explicitly authorized simulator live tests.
- keys:manage: list, create and revoke workspace keys. Delegation cannot exceed caller scopes or expiration; delegated keys are independent and must be revoked individually. Never expose token/hash in inventory; new secrets appear only on creation or rotation.
- members:manage: owner-only listing, assignment and removal of existing users.
- retention:write: configure opt-in raw payload expiration with explicit confirmation; raw_days null disables future pruning.

For example, POST /rules/{id}/enabled with {"enabled":false} is idempotent. POST /adapters accepts a JSON definition object and returns the immutable version ID. GET /adapters lists family IDs; GET /adapters/{id}/versions lists version IDs and definitions. POST /sources/{id}/adapter with {"version":"VERSION_ULID"} binds that version. Provider/destination credentials are never included in inventory.

All API errors produced by the exception handler include a stable code and message (and validation errors for 422). Server exception details are not returned even with debug enabled. Existing source and receipt tokens use distinct authentication schemes; Telegram native updates use the secret header. List endpoints support page/per_page; reports use cursor pagination.

Session login, installation and account creation remain session/CLI-only. CSV export and calendar UI are not exposed as direct developer API actions; report history and rotation/override inventory are available instead. No destructive generic resource-delete route is exposed. OpenAPI describes supported routes and principal fields; conditional domain validation is enforced by application services. Route contract test checks declared methods, authentication schemes and known scopes, not full schema conformance.

Verification: 93 documented operations, route/security/scope contract test (367 assertions), management feature test (75 assertions), complete MariaDB/Redis suite (64 tests / 1410 assertions), Pint, Larastan, TypeScript and Vite build passed. No live provider sends. See P4-STATUS.md.

Content retention: GET /retention (reports:read), POST /retention/content (retention:write, content_days null or 1-3650, explicit confirm). Daily rollup read GET /reports/rollups (reports:read), refresh POST /reports/rollups (reports:write, from/to completed UTC dates, up to 31 days). Historical simulator returns 410 content_expired after canonical redaction. See REPORTING.md.
