# Decision 0002: Async pipeline security posture

**Status:** accepted
**Date:** 2026-05-28
**Owner:** content_graph maintainers
**Affects:** Phase 2+ of `.plan/content-graph-async-import.md`

## Context

The async import pipeline (POST receive → queue → apply) is the first
place in the module that accepts untrusted input over HTTP. The
attack surface includes: a multipart upload, a long-lived status
endpoint, polled by a different host on a different schedule, and an
applier that mutates the target site's content tree.

This decision records the security posture committed to before Phase
2 code lands, so a future maintainer can't quietly drift from the
guarantees. Each item is binding; deviating from one is a decision
that needs its own ADR.

## Decisions

### 1. Roles never cross the boundary

Incoming User payloads have their `roles` field discarded by
`EntityApplier` regardless of what the package carries. Newly-created
users land with `authenticated` only (plus the existing user_stub
`status=0` block awaiting admin activation). Existing users on the
target keep whatever roles the target admin granted them.

**Why:** Roles are an authorization concern, not a content concern.
Mapping them across environments either creates orphan role
assignments or silently drops them; both are surprising. Cleanest
posture is "roles change only via the target admin UI." Eliminates a
privilege-escalation vector even if push credentials leak.

**Where:** `EntityApplier::STRIPPED_FIELDS_BY_ENTITY_TYPE`.

### 2. Replay protection via signed timestamp + skew window

Phase 2's POST controller requires a `request_timestamp` field (Unix
epoch seconds) in the multipart body. Server rejects if
`abs(now - timestamp) > replay_window_seconds` (config, default 600).
Combined with HTTPS transport security and `request_id` dedup, a
captured request can be replayed within the window but resolves to
the same job_uuid (idempotent); outside the window it's rejected
with `replay_window_exceeded`.

**Why:** HTTPS prevents capture; `request_id` prevents same-content
duplicates. The timestamp gating is defense in depth — if either of
the other layers fails, an attacker still can't sit on a captured
request indefinitely. Also surfaces clock-skew issues in logs as
detectable failures rather than silent successes.

### 3. Zip bomb mitigations enforced before extraction

The package validator (Phase 2 pre-apply step) caps:
- Max total decompressed size: 2 GiB (config: `package_max_total_bytes`)
- Max per-entry decompressed size: 2 GiB (config: `package_max_entry_bytes`,
  stays below the pre-ZIP64 4 GiB single-entry ceiling)
- Max file count: 50,000 entries (config: `package_max_file_count`)
- Max compression ratio: 1000:1 (config: `package_max_compression_ratio`,
  refused, not even logged as warning)

All four are config-overridable via `drush config:set content_graph.async <key> <value>`.
Values ≤ 0 fall back to the `DEFAULT_*` constants in `PackageValidator`.

Stream-decompress per-entry; never extract the full zip to disk in
one shot. Validator runs before any apply work.

> **Revision history (2026-06-05).** Reconciled with implementation
> after Codex review: prior wording said "2 GB" without specifying
> total vs per-entry. The implementation had drifted to 5 GiB total /
> 2 GiB per-entry undocumented. Aligned both ends to 2 GiB / 2 GiB
> and added the two missing config keys. Operators on the prior
> default get a stricter total cap and should test against their
> typical package sizes; raise `package_max_total_bytes` if needed
> and document the deviation in the deployment notes.

### 4. Path traversal prevention on package contents

Asset URIs and entity payload paths are canonicalized at receive
time. Anything resolving outside the configured `private://content-graph/jobs/`
parking directory or the configured asset roots is rejected with
`path_traversal_attempt`. `package_uri` on the job row is
server-constructed from `job_uuid` only — never honors a
client-supplied path.

### 5. Status token handling

- Generated as `bin2hex(random_bytes(32))` (256-bit, cryptographically secure)
- Returned exactly once in the POST 202 response body
- Never logged anywhere (audit logger calls in Phase 2 to enforce)
- Never echoed back from the status endpoint
- Compared via `hash_equals()` at the controller (constant-time)
- Drush local cache at `~/.cg-jobs/{uuid}.json` uses `chmod 0600`

### 6. operator_uuid is audit-only

The `operator_uuid` field on the job row identifies the SOURCE site
or operator for audit logging. It is NOT authoritative for any
authorization decision. The `received_by_uid` field — the Drupal
user that authenticated the POST — is the only authoritative
authorization identity. A code comment and a kernel test enforce
this so a future maintainer can't accidentally trust `operator_uuid`
for permission checks.

### 7. TLS verification on outbound polling

`cgia --remote --async --wait` polls the target's status endpoint.
The HTTP client defaults to strict cert validation (`verify => TRUE`
in Guzzle terms). `--insecure` is permitted only when the target URL
is `localhost` or `*.test` — for any public hostname the flag is
refused. Documented as dev-only.

### 8. Sensitive field redaction is opt-out, not opt-in

The default `SensitiveFieldRedactor` denylist (`['pass']`) is the
minimum baseline. Sites with custom fields holding API keys, OAuth
tokens, secret URLs, or PII can extend the denylist via the
`content_graph.sensitive_fields` config key. Phase 2 docs include
a redactor-checklist for site builders to run when adopting the
module: enumerate all fields, classify which are secrets, extend
the denylist.

### 9. Disk privacy of parked zips documented

`private://content-graph/jobs/{uuid}.zip` is access-restricted by
Drupal's private filesystem. The OS user running PHP can read it.
For shared hosting environments where this matters, the Phase 7 ops
docs cover filesystem-layer encryption (LUKS / KMS-backed S3 /
provider-specific encryption-at-rest).

### 10. Permission gate documented as admin-grade

The `apply content graph imports` permission is documented as
admin-grade. Default install grants it to no role; operators must
explicitly assign it during setup. The README emphasizes the
implications (anyone with this permission can write content to any
entity type on this site).

## Out of scope (separate ADRs if pursued)

- **OAuth / JWT authentication.** Phase 2 uses Drupal's built-in
  basic auth via the permission gate. OAuth would buy revocability
  and per-source-site scoping but adds significant complexity.
  Revisit if customers explicitly ask.
- **HMAC-signed request bodies.** Timestamp gating is unsigned;
  trust is in HTTPS. HMAC would catch bodies tampered at proxies
  inside the trusted network. Defer until there's a concrete
  threat model that demands it.
- **Multi-tenant isolation beyond status_token.** Different
  operators can't read each other's jobs (status_token gates that).
  No further isolation in v1.
- **Audit log replication / SIEM integration.** Job rows + Drupal
  watchdog are the source of truth in v1. Streaming to external
  SIEM is a future concern.
