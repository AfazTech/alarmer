# Canonical alert contract and policy model

Status: initial design contract, subject to versioned implementation and contract tests.

## 1. Canonical event v1

```json
{
  "schema_version": "1.0",
  "event_id": "zabbix-10254-firing",
  "external_alert_id": "10254",
  "type": "network.bgp.down",
  "title": "BGP Session Down",
  "message": "BGP session with AS65001 is down",
  "severity": "critical",
  "status": "firing",
  "resource": "EDGE-01",
  "occurred_at": "2026-12-07T10:00:00Z",
  "labels": {"team": "network", "datacenter": "DC1"},
  "metadata": {"peer_asn": 65001, "peer_ip": "192.0.2.1"}
}
```

Required: schema_version, event_id, type, title, status, occurred_at. Optional: external_alert_id, message, severity, resource, labels, metadata; default severity unknown and empty maps. Supported status firing/recovery; scheduled reminders emit firing events. Severity unknown/info/warning/error/critical, mapped from source-specific values. Validate types, sizes, UTF-8, key limits and RFC3339 timestamps; label values strings and metadata JSON with bounded depth. Unknown fields are rejected or mapped explicitly into metadata by adapter. Enforce compatible version negotiation. Source ID, workspace ID, received_at and internal IDs are assigned by the authenticated server, never trusted from arbitrary payload. Native sources provide event_id; adapters derive one from a stable upstream event identifier or a documented source-specific dedup key. Do not collapse distinct occurrences merely because bodies are equal.

Transport envelope retains source, receipt ID, headers allowlist, raw data (subject to retention), received_at and mapping revision. Built-in and custom adapters transform to canonical data with explicit defaults, JSONPath extraction, bounded regex, typed conversions, conditional/value mapping. Reject invalid required fields with actionable errors; asynchronous failures visible in source history and do not execute rules. Provide sample mapping and preview. Raw payload is not the authoritative rule input; approved extension values flow through metadata.

## 2. Identity, grouping and state

- Request idempotency: unique workspace + source + event_id; same key/different content is conflict, not a new event.
- Alert identity: workspace + rule + configured correlation key. Prefer external_alert_id when stable, otherwise deterministic hash of type/resource/selected identity labels; canonicalize ordering and exclude volatile fields. Define matching recovery key independent of firing/recovery status. Distinct event IDs can update the same active alert.
- Grouping is a separate policy dimension: selected labels and time window; grouped delivery must preserve member alert identity and history.
- Alert lifecycle: active, resolved, expired (with timestamps). Acknowledgement and silence are independent attributes/records. Pending work belongs to execution/delivery state, not the alert lifecycle. Reopening creates a new generation or a documented configured transition. Never confuse provider delivery receipts with resolution.
- Resolve sources: automatic matched recovery event, authorized manual operation and user-configured condition/time policy; all configurable. Late/duplicate recovery must not close a newer unrelated generation; use correlation and ordering guards. Record stale events and ambiguity rather than silently mutating the wrong alert.
- Silence and maintenance suppress configured deliveries, not ingestion/history. Expiry and stop policies cancel applicable future steps. Recovery messages are optional.

## 3. Policy representation

Both builders edit one versioned typed graph. Example (illustrative; implementation publishes JSON Schema):

```json
{
  "schema_version": "1.0",
  "sources": ["zabbix-dc1"],
  "match": {
    "op": "and",
    "args": [
      {"path": "severity", "op": "eq", "value": "critical"},
      {"path": "labels.datacenter", "op": "eq", "value": "DC1"}
    ]
  },
  "identity": ["external_alert_id"],
  "entry": "notify",
  "nodes": [
    {"id": "notify", "kind": "notification", "destinations": ["network-telegram", "network-bale"], "next": "wait"},
    {"id": "wait", "kind": "delay", "seconds": 300, "next": "check"},
    {"id": "check", "kind": "condition", "expression": {"path": "alert.acknowledged", "op": "eq", "value": false}, "true": "sms", "false": "end"},
    {"id": "sms", "kind": "notification", "destinations": ["oncall-sms"], "next": "end"},
    {"id": "end", "kind": "finish"}
  ],
  "resolve": {"automatic_recovery": true, "manual": true, "conditional": null}
}
```

Names in examples are logical aliases; persisted definitions reference immutable IDs/versions. Validate graph entry, reachable references, node and edge types, allowed fields/operators, resource limits, permissions and module capabilities. Support nested boolean expressions, typed comparisons, presence, bounded regex and time-based conditions; no eval or shell. Publish immutable revision; rollback publishes a new active revision referencing previous definition. Active runs remain pinned by default. Simple form cannot rewrite an advanced graph lossily; allow safe subset editing or switch to advanced mode.

## 4. Template and delivery context

Expose canonical event, current alert, group, workspace-safe contact data, delivery and schedule context. No secrets, arbitrary object traversal, remote I/O or executable code. Allow interpolation, conditionals, bounded loops, date formatting and escaping per channel. Separate SMS length/segment estimate, call content and webhook JSON validation. Preview with fixture data. Notification attempt keys derive from workspace, alert generation, execution/node, occurrence, recipient and destination; retry attempts share the logical delivery key.

## 5. Scheduling

Use named IANA zone with UTC persistence, explicit Cron/interval/one-time schedule semantics and occurrence identity. For DST, document skip/shift for nonexistent time and first/second/both policy for ambiguous times; default one logical occurrence, with visible preview. Missed-run choices skip, coalesce or bounded catch-up. Intervals distinguish elapsed duration from local wall-clock schedules. Preview upcoming times; test leap dates, DST, clock skew and concurrent scheduler claims.
