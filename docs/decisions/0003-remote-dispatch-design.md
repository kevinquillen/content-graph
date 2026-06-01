# Decision 0003: Remote dispatch design (Send to remote)

**Status:** accepted
**Date:** 2026-06-01
**Owner:** content_graph maintainers
**Affects:** `modules/content_graph_staging/` submodule

## Context

ADR 0002 covers the **receive** side: what the target site does when
an untrusted POST arrives. This ADR covers the **send** side — the
source-side machinery that decides what to push, where, when, and
under what authority.

Source-side concerns are different from receive-side concerns:

- The operator's identity matters (editor exfiltration is the threat).
- Credentials live somewhere the source site can reach (key storage).
- Bytes sit briefly on source disk while uploading.
- A push that fails needs to surface why, not silently fail.
- An accidental push to "production" instead of "staging" needs a
  guardrail.

This ADR records the source-side posture so a future maintainer can't
quietly drift from the guarantees. Each item is binding; deviating is
its own ADR.

## Decisions

### 1. Push only, no pull

The source POSTs packages to the target's `/content-graph/import-async`
endpoint. The target queues them; the source polls (or proxies through
the dispatch listing) for status.

**Why:** The async receive endpoint already exists from ADR 0002.
Adding a pull model would mean the target has outbound network access
to the source — exactly backwards from typical staging firewalls
where the target is the more-locked-down environment. Push fits the
common deployment shape.

**Reconsider when:** A customer has a hard requirement that target
cannot accept inbound HTTP. At that point a "source enqueues, target
pulls via API token" model could be added as a parallel mode.

### 2. Credentials live in Key module, never in config

`StagingDestination` config entities hold a `key_id` referring to a
Drupal Key entity. The dispatcher resolves the key value via
`KeyRepositoryInterface` at dispatch time. Config-sync exports only
the reference; the secret stays in whatever backend Key is configured
for (file, env var, vault, etc.).

**Why:** Putting passwords in active config means they end up in
`config/sync/*.yml`, committed to git, copied around in backups. Key
module separates the reference from the storage backend, which is
the standard Drupal pattern for secrets-not-in-config.

**Where:** `StagingDestination::getKeyId()` returns the id;
`StagingDispatcher::resolveKeyValue()` materializes the value.

### 3. Two-tier permission with protected destinations

- `send content graph to staging` — basic send capability.
- `dispatch to protected destinations` — required additionally for
  any destination flagged `protected`.
- `administer content graph staging` — manage destinations.

Operator flips `protected` on production-grade destinations to keep
editors with the basic permission from routing prod content there.
The protected check fires BEFORE key resolution so unauthorized
callers can't probe key config via error-message shape.

**Why:** Single-permission model means "all editors can send
anywhere any admin has configured." That's too coarse for any site
where staging and production are both destinations. Two-tier with
the protected flag is the smallest meaningful escalation.

**Out of scope:** Per-destination ACL (which user can dispatch to
which destination). Deferred until a customer asks; protected/non-
protected covers the common case.

### 4. Per-root view-access enforced at dispatch time

`StagingDispatcher.assertRootAccess()` calls `EntityInterface::access('view')`
against the current user for each declared root. Refuses the entire
dispatch on first failure (no partial selections).

**Why:** The package builder is also used by the indexer and
rebuilder, which are system-level tasks that legitimately walk
everything regardless of user. Putting the access check on the
builder would break those. The dispatcher is the user-facing
surface; it's where operator identity matters.

**Drush invocations:** When run under uid 1 (default `drush
--user=1`), Drupal's access system grants everything, so the check
passes silently. Drush running as an unprivileged user is gated
the same way the web UI is.

### 5. Outbound storage in private://, hard refuse on missing config

Built packages land at `private://content_graph_staging/outbound/`
during the push window. Dispatcher REFUSES to run if
`file_private_path` isn't configured — no fallback to `temporary://`.

**Why:** A package payload is the full content closure: drafts, PII,
anything the editor could see. Falling back to `temporary://`
(which on misconfigured servers can be `sites/default/files/tmp`)
risks web-reachable bytes. Failing to dispatch is a one-time setup
inconvenience; leaking content is irreversible.

**Cleanup:** Dispatcher unlinks in a finally. `StagingRetentionService`
sweeps stragglers older than 10 minutes on cron — handles the rare
crash-mid-push case.

### 6. Source-side size cap

`max_package_bytes` config (default 500 MB). Built packages exceeding
the cap are refused before push and logged.

**Why:** A 5000-row bulk selection with media closure can produce
a multi-GB package. Pushing it ties up the queue, exhausts upload
timeouts, and potentially fills target disk. Surprising for the
operator and bad for everyone else on the target. Soft refuse with
a clear message; operator can raise the cap if they really mean it.

### 7. Status token mirrors ADR 0002 §5 handling on the source side

- Returned by the remote in the 202 body alongside `job_uuid`.
- Persisted in the dispatch log row (`status_token` column).
- Used for subsequent status proxy + cancel calls via the
  `X-Content-Graph-Status-Token` header.
- Compared via `hash_equals()` on the receive side (already enforced
  per ADR 0002).
- Source-side log row is access-restricted by Drupal admin
  permissions; an attacker with read access to the dispatch log
  table also has DB read, in which case status tokens are not the
  weakest link.

### 8. Credentials scrubbed from logged exception messages

The dispatcher's `scrubMessage()` regex-replaces `scheme://user:pass@`
URL credentials with `REDACTED:REDACTED` before writing to dblog
or persisting to `DispatchResult.error`.

**Why:** Guzzle exception messages occasionally include the full
request URL in their text. Basic-auth credentials in URLs end up
in stack traces, watchdog, and the dispatch log otherwise.

### 9. Retry creates a new dispatch row, never modifies the original

The Retry form reads the original row's `roots_json` + `destination_id`
+ `note`, calls `dispatcher.dispatch()` afresh. A new row is
written; the original row is unchanged.

**Why:** Audit trail invariant. The original push happened; that's
historical fact. Mutating it would lose the failure record.
Operators get "what we tried" + "what we tried next" as separate
rows, can correlate by `package_uuid` if needed.

**Note:** Retry sends a freshly-built package, which may differ
from the original if source content has shifted between attempts.
This is desirable (latest snapshot) but documented in the README.

### 10. Insecure destination is loud, not quiet

When a destination's `insecure_allowed` flag is set:

- INSECURE badge in the destinations listing (visual).
- Every dispatch to that destination logs a watchdog warning.
- The dispatch picker labels the destination `[INSECURE]`.

**Why:** Operators flip the flag for one-off debugging and forget.
Quiet acceptance lets plaintext traffic continue indefinitely; loud
acceptance keeps the issue visible in the operational log feed.

### 11. Dispatch log retention bounded

`dispatch_log_retention_seconds` config (default 90 days). Rows
older than the cutoff are deleted on cron. `0` disables.

**Why:** Unbounded growth becomes a real ops issue at high editor
volume. 90 days covers most "what shipped last quarter?" forensic
questions. Operators with audit requirements can set higher or
disable.

## Out of scope (separate ADRs if pursued)

- **Pull model.** See §1. Defer until concrete need.
- **Webhook status push from remote.** Status today is poll-only
  via the status proxy. Push from remote would mean the target has
  outbound network access to the source (firewall implications) and
  the source needs an inbound endpoint with its own auth. Defer
  until a customer asks.
- **Per-destination ACL.** §3's protected flag covers the common
  "editors can't push to prod" case. Finer-grained ACL (role X
  can push to destination Y but not Z) defers.
- **Diff preview before dispatch.** The original Send to Staging
  plan called for a confirm form showing per-entity create/update/
  skip/conflict counts using the planner in dry-run. Worth doing;
  not yet built. Tracked in `docs/follow-ups.md`.
- **OAuth / JWT for push auth.** Same posture as ADR 0002 §out-of-
  scope — basic auth + Key is the v1 model. Revisit if customers
  explicitly need revocable per-source tokens.
- **Multi-destination single-dispatch.** A bulk action that pushes
  to N destinations at once would need transactional semantics
  ("succeed everywhere or fail closed") that the async pipeline
  doesn't currently support. Defer.
