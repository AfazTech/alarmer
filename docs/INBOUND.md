# P3 inbound channels and manual events

## Inbound relay contract

Create a source of type email, telegram, bale or sms from Workspaces > Sources. Copy the one-time token and configure a trusted external relay. POST to /api/v1/inbound/{channel}/{source} with Authorization: Bearer <source token> and Content-Type: application/json. Use HTTPS. The token is scoped to the source and transport and is stored only as a hash; rotation invalidates the previous token. Disabling the source rejects new receipts.

Without a custom adapter the accepted JSON envelope has schema_version ("1.0"), message_id (stable unique string per source, up to 160 characters), sender and recipient (strings, up to 255 characters), body (plain text, up to 8192 characters), occurred_at (RFC3339 with offset), optional subject and conversation_id. Maximum request size 64 KiB. No attachments or arbitrary nested fields in the default envelope. Example:

    {"schema_version":"1.0","message_id":"msg-42","sender":"noc@example.invalid","recipient":"alerts@example.invalid","subject":"BGP down","body":"Peer offline","occurred_at":"2026-12-08T10:00:00Z"}

The normalized event has type message.<channel>, severity info, status firing, event_id and external_alert_id set to channel:message_id, title from subject or a channel default, message from body, labels.channel, and sender/recipient/conversation_id in metadata. Create a routing rule on the source to match and deliver. Each distinct message is independent by default; custom mapping can define a stable incident correlation identity, severity and recovery semantics.

A custom adapter revision can be bound to any relay source, replacing the default envelope mapping with the existing bounded JSON Mapping engine. The relay is responsible for a stable event ID and correctly verified sender information. The API authenticates the relay, not the claimed underlying sender. A native Telegram webhook is now supported: POST /api/v1/telegram-updates/{source}, using the source token as setWebhook secret_token (X-Telegram-Bot-Api-Secret-Token). It handles message/channel_post text or captions, normalizes into the same envelope, ignores unsupported update types, and deduplicates by update_id. Configure allowed_updates to message and channel_post; rotate the webhook secret when rotating the source token. See https://core.telegram.org/bots/api#setwebhook. The supplied standalone relay supports Bale getUpdates polling, MTA email pipes and authenticated SMS gateway adapters. Direct IMAP/POP mailbox polling and proprietary SMS vendor callback implementations are not included. A trusted external relay must validate incoming provider events, apply sender/recipient allowlists as needed and deliver them using the source token. Do not expose source tokens to end users or include them in message content.

Success returns 202 for a new receipt or 200 for an identical normalized duplicate. Reusing an event ID with changed canonical content returns 409. Invalid input returns 422, unauthorized/disabled source or wrong channel returns 401, unsupported content type 415. Standard request throttling applies. Ingress and outbox are committed together; the usual worker evaluates the rule. The receipt is not a delivery confirmation.

## Manual source

Owner/admin creates a manual source; it has no usable external API token and cannot be rotated. Owner/admin/operator may use Submit event on an enabled manual source. Viewer cannot submit. The UI provides event ID, correlation ID, type, title, optional message/resource, severity, firing/recovery status and occurred_at. Defaults prefill the event/correlation IDs and timestamp. Use a new event ID and the same correlation ID for recovery. The server records the authenticated actor in canonical metadata and the audit log (only IDs, not message content). Resubmitting the same event with unchanged content and actor does not duplicate it. The event follows normal durable ingress and notification rules; this is a live action, not a simulator. No cross-workspace source access.

## Verification

Base main 28f0e3a. Isolated Netherlands development environment. SQLite: 48 tests / 601 assertions (three intended infrastructure skips). MariaDB + Redis: 48 tests / 626 assertions, no skips. Pint 114 files passed, Larastan passed, frontend graph unit test, TypeScript, Vite build and diff check passed. Tests cover each of the four relay transports, wrong channel and token rejection, deduplication/conflict, invalid timestamp, source disabling, custom mapping and token rotation, manual role and tenant isolation, actor audit, manual firing/recovery and cancellation. No live external provider calls or production deployment. Direct provider integrations, interactive callbacks, delivery receipts and final CI remain to be verified.


## Deployable relay (Python 3, Linux)

The repository includes tools/relays/alarmer_relay.py, requiring no third-party packages. Run as a dedicated unprivileged user. Configure ALARMER_RELAY_URL (full HTTPS /api/v1/inbound/{channel}/{source} URL), ALARMER_SOURCE_TOKEN and ALARMER_ALLOWED_SENDERS (comma-separated exact trusted sender identities) in a private environment file. Do not pass tokens on the command line or log them. Each deployment uses a separate source and token. Relay requests validate TLS, reject redirects and return nonzero on failure; retry without changing message identity. Only plain text messages within the envelope limits are accepted.

Email: configure your existing trusted MTA to pipe RFC822 input to:

    python3 tools/relays/alarmer_relay.py email --sender "$ENVELOPE_SENDER" --recipient "$ENVELOPE_RECIPIENT"

The MTA must provide the actual envelope addresses, enforce sender authentication/allowlisting before invocation and handle temporary failure retries. Never construct shell commands from raw addresses; use safe argument passing. Valid Date and Message-ID headers are required. The stable identity includes the envelope addresses and Message-ID. Attachments and HTML-only messages are not delivered. The relay is not an SMTP listener or IMAP client.

Bale: set BALE_BOT_TOKEN in the private environment and use the official getUpdates polling endpoint:

    python3 tools/relays/alarmer_relay.py bale --state /var/lib/alarmer-relay/bale.offset

Use a service or timer to repeat this command, with a private state directory and exactly one polling consumer for each bot. Allowlist numeric sender IDs. The offset is persisted atomically only after successful delivery (or deliberately ignored unsupported/unauthorized messages). A lock prevents overlapping consumers sharing the same state file. Existing webhooks must be removed by the bot administrator before enabling polling. Do not reset the offset while processing production messages.

SMS: an authenticated vendor gateway adapter must supply verified sender/recipient, stable message_id, body and offset-aware occurred_at JSON on stdin:

    python3 tools/relays/alarmer_relay.py sms

The gateway is responsible for authenticating its proprietary vendor callback and retrying temporary failures. The relay authenticates to Alarmer; it does not claim to verify arbitrary vendor signatures. This allows provider-neutral integration without hardcoding one commercial provider. Live MTA, Bale bot and SMS gateway setup requires operator credentials and explicit authorization.
