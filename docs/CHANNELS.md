# P3 outbound channels

Seven internal channel drivers are registered: Telegram, email, HTTPS webhook, Bale, SMS, voice call, and push. The driver contract exposes public capability metadata, configuration validation and send. Bot and email channels support opt-in signed acknowledgement links; shared SMS/Call/Push gateways support authenticated terminal delivery receipts. See P3-STATUS.md. Driver registration is internal, not arbitrary tenant code. No new dependencies.

## Configuration and status

Owner/admin: Alerts and routing > Destinations. Bale uses chat ID and bot token, posts JSON to the official Bale Bot API (https://docs.bale.ai/), and requires a positive bot API acknowledgement. SMS and Call require an E.164 number; Push requires an opaque device reference. These three channels require a compatible public HTTPS gateway endpoint and a bearer token. Configuration is encrypted at rest; endpoint, target and credentials are excluded from diagnostics and flashed validation data. Each destination retains its own rate limit. Existing Telegram, email and webhook configuration is unchanged.

Communication channels page displays capability metadata, stored configuration status and the latest delivery state; this is not a live health probe. The existing template preview supports all seven channels and never sends. Text template limits: Telegram/Bale 4000 characters, SMS 1600, Call/Push 2000. SMS segmentation, actual text-to-speech or push delivery are the gateway's responsibility. The limits are local policy, not claims about individual vendor limits. Default gateway bodies exceeding the local limit fail before transport. Group size caps are 15 for bot channels and 5 for gateway channels. Reusable bot/gateway providers, credential rotation and shared intervals are now available; see PROVIDERS.md. Managed provider and custom SMTP integrations remain P3 work.

## Alarmer HTTPS Gateway v1

The SMS, Call and Push drivers use a vendor-neutral integration contract; they do not directly implement any commercial SMS service, telephony provider or Firebase. Deploy or integrate a compatible gateway to perform actual provider operations. Use a public HTTPS hostname on port 443, with the existing DNS pinning, public IPv4 checks, TLS verification, no redirects/proxies and bounded response/timeouts.

Request: HTTP POST, Content-Type application/json, Authorization Bearer <configured token>, Idempotency-Key <delivery ID>.
JSON object fields: schema_version ("1.0"), channel ("sms", "call" or "push"), delivery_id (stable logical delivery identifier), target (E.164 number or push device reference), message (rendered plain text).
Success: HTTP 2xx with JSON {"accepted":true,"id":"provider-request-id"}. ID must be a nonempty string, up to 128 characters from the supported identifier alphabet. Acceptance means submission, not end-user receipt. Gateway should deduplicate by Idempotency-Key and report acceptance only after durable submission. An unconfirmed 2xx is unknown. HTTP 429 or definite pre-send connection failure is retryable; definite 4xx rejection is permanent except ambiguous 408/409. Other uncertain outcomes are unknown, not automatically resent. The existing retry and failover policies apply. No credentials in the gateway JSON body. Do not send arbitrary secrets in the message template.

## Evidence

Base main 5bc9d7a; isolated Netherlands development environment. SQLite 43 tests / 473 assertions (three intended infra skips); MariaDB and Redis 43 tests / 498 assertions (no skips). Pint 107 files passed; Larastan passed; frontend graph unit test, TypeScript and Vite build passed. Tests verify all seven outbound driver contracts using fake transports, gateway authentication argument and payload, body bounds, endpoint/token/recipient validation, Bale endpoint, encrypted destination persistence and scoped/redacted diagnostics, and routing/rendering of an SMS delivery. Actual external connectivity, live sends and gateway-side behavior were not tested. No production deployment. New CI revision pending.

Remaining: real provider adapters, live health/test-send workflow, reusable provider instances, provider-wide rate limits, isolated workloads, inbound sources, contacts and on-call, callbacks/receipts. The later verification-test workflow and callback support are implemented; no actual external test has been authorized or performed. See P3-STATUS.md.
