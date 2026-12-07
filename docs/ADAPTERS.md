# Versioned input adapters

A source transport is independent of its mapping. Native API always accepts canonical v1 JSON. A webhook accepts canonical JSON when unbound, or uses its explicitly selected immutable adapter revision. An owner/admin can open Sources > Adapters, preview a JSON definition against sample input, publish a new family or append a revision to a family, export/import JSON, then bind a revision ID in the Sources page. Clear the binding to restore native canonical behavior. Publishing does not change existing bindings. Prior events retain their revision and canonical output. Do not reuse event IDs when a changed mapping intentionally changes the event; same ID/different canonical content is a 409 conflict. Unmapped raw fields do not affect canonical idempotency.

## Definition v1

The JSON object contains version (integer 1) and fields (object keyed by canonical field name, excluding schema_version which is assigned by the engine). Required mappings: event_id, type, title, status, occurred_at. Each field takes exactly one path or constant. Optional default applies only when a path is missing (not null). Paths support the restricted JSONPath subset $.object.field[0].value, up to 12 segments. No recursive descent, filters, wildcards or executable expressions.

Processing order: extract/default, optional regex, optional conversion, optional typed value mapping, canonical validation. Regex is a bounded PCRE subset (128-byte pattern, 2048-byte input, fixed match/depth limits, no inline flags/verbs or lookarounds, first capture or full match). Supported conversions: string, integer, boolean and unix_seconds (nonnegative UTC seconds through year 9999). Value maps are lists of up to 32 unique scalar from/to pairs, matched by strict type; unmatched values fail. Definitions/payloads limited to 64 KiB; canonical output is validated by the same native contract. No code execution, remote lookups or provider sends in preview.

Example field definitions:
```json
{"event_id":{"path":"$.event.id","convert":"string"},"severity":{"path":"$.level","default":"warning","values":[{"from":"warning","to":"warning"},{"from":"fatal","to":"critical"}]}}
```

## Initial built-in template: Zabbix

The included editable Zabbix template expects one explicitly configured webhook event object (not arbitrary Zabbix API responses or Grafana multi-alert batches):
```json
{"event_id":"10254","problem_id":"10254","name":"BGP Session Down","host":"EDGE-01","timestamp":1796637600,"value":"1","severity":"4"}
```
Configure your Zabbix webhook to emit this shape with a unique event_id for each firing/recovery occurrence, the same problem_id for recovery correlation, value 1 for firing or 0 for recovery, and a Unix timestamp in seconds. Severity 0 through 5 is mapped to the canonical levels. This is a template, not a live Zabbix integration test.

## Scope

Validation and mapping take place before durable acceptance to support immediate 422/409 and deterministic event IDs. The queue handles the accepted canonical event and evaluates rules without re-reading a mutable adapter binding. Invalid input creates no accepted event or outbox; rejection history, wider JSONPath syntax, complex conditional expressions, additional vendor presets and public management API parity remain future work. Management is currently authenticated web UI, with source ingestion on the existing versioned REST endpoints. No external service credentials are required.

## Verification (2026-12-07)

Tested in an isolated Netherlands development checkout based on main 7e18226. PHP 8.3.6: composer test passed 16 tests / 121 assertions (2 intentional infrastructure skips); vendor/bin/phpunit -c phpunit.mariadb.xml passed all 16 tests / 135 assertions on isolated MariaDB and Redis. Includes preview without persistence, immutable revisions, explicit source binding, pinned event revision, mapped deduplication/recovery event ingestion, cross-tenant authorization, invalid definitions/input, non-finite numbers, restricted paths, regex, typed conversions and value maps. composer lint passed 47 files; composer analyse passed; npm run typecheck and npm run build passed before the final PHP-only validation change. No live vendor calls or production deployment. CI on the pushed revision remains to be checked.
