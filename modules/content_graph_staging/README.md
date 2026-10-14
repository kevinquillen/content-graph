# Content Graph Remote Dispatch

> **Experimental.** Its routes, configuration, permissions and stored data
> may change between releases without an upgrade path. See
> [Experimental parts](../../README.md#experimental-parts).

Source-side affordances for pushing `content_graph` packages to remote
destinations (staging, QA, peer production — anywhere a content_graph
receiver lives). Provides remote destination config entities, a
dispatcher service, an audit log, and a Send-to-remote bulk action.

> The module's machine name is `content_graph_staging` for historical
> reasons. User-facing labels are destination-neutral; nothing in this
> pipeline assumes the receiver is a non-production environment.

## Mental model

```
   editor selection
        │
        ▼
   bulk action
        │
        ▼
   StagingDispatcher ──► ContentPackageBuilder
        │                      │
        │                      ▼
        │              temporary:// scratch
        ▼                      │
   AsyncRemoteImportClient ◄───┘
   (TLS, basic auth, multipart upload)
        │
        ▼
   remote /content-graph/import-async
        │  (200 → 202 + job_uuid)
        ▼
   remote queues the job
        │
        ▼
   dispatch_log row: (destination, package_uuid, remote_job_uuid, status, error)
```

Every dispatch — success OR failure — writes one row to
`content_graph_staging_dispatch`. Operators audit pushes at
`/admin/content/content-graph/dispatches`; click-through to the
remote's `/admin/content/content-graph/import-jobs` to track job
state on the receiver side.

## Prerequisites

**Private files must be configured.** The dispatcher writes outbound
packages to `private://content_graph_staging/outbound/` before
pushing. Drupal's `private://` stream wrapper requires
`$settings['file_private_path']` to be set in `settings.php` and the
directory to live outside the web root (or behind a `.htaccess deny`).

If private files aren't configured, the dispatcher refuses to run
rather than falling back to a web-reachable scheme. Package payloads
carry the full content closure — drafts, PII, anything the editor
could see — and don't belong in `sites/default/files`.

A cron pass (`StagingRetentionService`) sweeps stranded packages
older than 10 minutes — protects against the rare crash-mid-push
case where the dispatcher's finally cleanup didn't run.

## Destinations

Configure at `/admin/config/services/content-graph/destinations`.

Each destination holds:

- `base_url` — remote site root (e.g. `https://staging.example.com`).
  The dispatcher appends `/content-graph/import-async`.
- `auth_username` — Drupal account on the remote that has the
  `apply content graph imports` permission.
- `key_id` — Key module key id resolving to the password. The
  secret is NEVER stored in config; only the reference travels via
  config-sync.
- `timeout_seconds` — per-push HTTP timeout (default 600).
- `insecure_allowed` — boolean opt-in to skipped TLS verify; only
  for trusted local environments. ADR 0002 §7 documents the
  consequences.

### Setting up the Key

```
drush ev '
\Drupal\key\Entity\Key::create([
  "id" => "staging_password",
  "label" => "Staging password",
  "key_type" => "authentication",
  "key_provider" => "config", // or "env", "file", etc.
  "key_provider_settings" => ["key_value" => "the-actual-password"],
])->save();
'
```

For production, prefer the `env` provider (reads from `$_ENV`) or
the `file` provider (reads from a path outside the repo).

## Permissions

- `administer content graph staging` — manage destinations. Restrict
  to operators only; lets the holder direct content to arbitrary
  external endpoints.
- `send content graph to staging` — use the bulk action.
- `dispatch to protected destinations` — additionally required when
  a destination is marked Protected (production-grade environments).
  Restrict to release managers / senior editors.

Before building, the dispatcher checks the sender's own `view` access
against everything the package would carry, not just the roots: every
entity in the dependency closure, every translation, and every stored
field. If any of it is hidden from the sender the dispatch is refused
outright, with one line per problem naming the visible entity and field
it comes from, never the hidden content itself. Editors with `send
content graph to staging` but restricted view access (e.g.
department-scoped roles) therefore cannot push hidden content via Send
to remote.

User entities are exempt: they travel as fixed attribution stubs, and
core shows another account's email and settings only to administrators.
Holders of `view all content graph entities` skip the check.

## Sensitive field handling

`SensitiveFieldRedactor` (in the main `content_graph` module)
redacts named fields from every outbound payload. Default denylist
is `[pass]` (user password hash only). Extend via config-sync:

```
drush config:set content_graph.redactor field_names \
  "[pass, field_api_token, field_oauth_refresh]"
```

Custom fields holding API keys, encrypted ciphertext, or OAuth
credentials MUST be added — the defaults don't cover site-specific
secrets. See the class docblock for details.

## Dispatch surfaces

### Bulk action

`/admin/content` → tick rows → "Send to a remote destination" → Apply.

Drupal shows the action's configuration form: destination picker
plus an optional note (forwarded to the remote import job listing).
Submit → one bundled package containing every selected node and its
closure → single push → message displays the remote `job_uuid`.

Closure traversal is the package builder's job, so shared
dependencies (taxonomies, media) ship once even when 20 selected
rows reference them.

### Per-entity operation

Every content entity's operations menu carries a "Send to a remote
destination" link (for users with the send permission). Works for
nodes, media, taxonomy terms, users, paragraphs — any content
entity type with UUIDs. Routes to a confirm form with destination
picker + note, dispatches one entity.

### Drush

```
drush content-graph:dispatch staging_a <uuid> [<uuid> ...] \
  [--entity-type=node] [--note='feature/X RC']

drush content-graph:dispatch-log [--limit=25]
```

Aliases: `cgds`, `cgdl`.

## Dispatches admin page

`/admin/content/content-graph/dispatches` lists every dispatch with
its remote job UUID, status, package size, error (when failed),
and an inline Retry link.

### Status proxy

Clicking a remote job UUID in the listing calls the remote's
`/content-graph/import-job/<uuid>` status endpoint using the stored
status token and renders the response. No need to log into the
remote to check job state.

### Retry

The Retry link on any row re-dispatches with the same roots +
destination + note. Available for failed AND successful dispatches
— operators may legitimately want to re-push a successful dispatch
when source content has shifted between the original and now.
Each retry writes its own log row; the original is never modified.

## Programmatic dispatch

```php
$dispatcher = \Drupal::service(StagingDispatcherInterface::class);
$result = $dispatcher->dispatch(
  roots: [
    ['entity_type' => 'node', 'uuid' => '...'],
    ['entity_type' => 'node', 'uuid' => '...'],
  ],
  destinationId: 'staging_a',
  note: 'feature/X release candidate',
);
if (!$result->isSuccess()) {
  // $result->error has the message; the log already has a row.
}
// $result->remoteJobUuid -> poll the remote with this for status.
```

Configuration errors (missing destination, missing key) throw.
Transport errors return a DispatchResult with `error` set.

## Limitations

- Push-only. No webhook or queue mode where the source enqueues
  and the target pulls.
- One destination per dispatch. Multiple destinations require
  separate dispatcher calls (and the bulk action only accepts one).
- No automatic retry on transport failure. The operator clicks
  Retry on the admin listing (or re-runs the drush command) when
  appropriate.
