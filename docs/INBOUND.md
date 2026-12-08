# P3 inbound channels and manual events

## Inbound relay contract

Create a source of type email, telegram, bale or sms from Workspaces > Sources. Copy the one-time token and configure a trusted external relay. POST to /api/v1/inbound/{channel}/{source} with Authorization: Bearer <source token> and Content-Type: application/json. Use HTTPS. The token is scoped to the source and transport and is stored only as a hash; rotation invalidates the previous token. Disabling the source rejects new receipts.

Without a custom adapter the accepted JSON envelope has schema_version ("1.0"), message_id (stable unique string per source, up to 160 characters), sender and recipient (strings, up to 255 characters), body (plain text, up to 8192 characters), occurred_at (RFC3339 with offset), optional subject and conversation_id. Maximum request size 64 KiB. No attachments or arbitrary nested fields in the default envelope. Example:

    {"schema_version":"1.0","message_id":"msg-42","sender":"noc@example.invalid","recipient":"alerts@example.invalid","subject":"BGP down","body":"Peer offline","occurred_at":"2026-12-08T10:00:00Z"}

The normalized event has type message.<channel>, severity info, status firing, event_id and external_alert_id set to channel:message_id, title from subject or a channel default, message from body, labels.channel, and sender/recipient/conversation_id in metadata. Create a routing rule on the source to match and deliver. Each distinct message is independent by default; custom mapping can define a stable incident correlation identity, severity and recovery semantics.

A custom adapter revision can be bound to any relay source, replacing the default envelope mapping with the existing bounded JSON Mapping engine. The relay is responsible for a stable event ID and correctly verified sender information. The API authenticates the relay, not the claimed underlying sender. Direct mailbox polling, SMTP reception, Telegram/Bale native webhook setup and vendor-specific SMS callback authentication are not implemented in this increment. A trusted external relay must validate incoming provider events, apply sender/recipient allowlists as needed and deliver them using the source token. Do not expose source tokens to end users or include them in message content.

Success returns 202 for a new receipt or 200 for an identical normalized duplicate. Reusing an event ID with changed canonical content returns 409. Invalid input returns 422, unauthorized/disabled source or wrong channel returns 401, unsupported content type 415. Standard request throttling applies. Ingress and outbox are committed together; the usual worker evaluates the rule. The receipt is not a delivery confirmation.

## Manual source

Owner/admin creates a manual source; it has no usable external API token and cannot be rotated. Owner/admin/operator may use Submit event on an enabled manual source. Viewer cannot submit. The UI provides event ID, correlation ID, type, title, optional message/resource, severity, firing/recovery status and occurred_at. Defaults prefill the event/correlation IDs and timestamp. Use a new event ID and the same correlation ID for recovery. The server records the authenticated actor in canonical metadata and the audit log (only IDs, not message content). Resubmitting the same event with unchanged content and actor does not duplicate it. The event follows normal durable ingress and notification rules; this is a live action, not a simulator. No cross-workspace source access.

## Verification

Base main 28f0e3a. Isolated Netherlands development environment. SQLite: 48 tests / 601 assertions (three intended infrastructure skips). MariaDB + Redis: 48 tests / 626 assertions, no skips. Pint 114 files passed, Larastan passed, frontend graph unit test, TypeScript, Vite build and diff check passed. Tests cover each of the four relay transports, wrong channel and token rejection, deduplication/conflict, invalid timestamp, source disabling, custom mapping and token rotation, manual role and tenant isolation, actor audit, manual firing/recovery and cancellation. No live external provider calls or production deployment. Direct provider integrations, interactive callbacks, delivery receipts and final CI remain to be verified.
