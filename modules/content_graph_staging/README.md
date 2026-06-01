# Content Graph Staging

Source-side affordances for pushing `content_graph` packages to staging
environments — destinations, dispatcher, audit log, and a Send to
Staging bulk action.

## Mental model

```
   editor selection
        │
        ▼
   bulk action ───► StagingDispatcher ──► AsyncRemoteImportClient ──► remote /content-graph/import-async
        │              │                       │                            │
        │              ▼                       ▼                            ▼
        │         ContentPackage          (TLS, basic auth,            remote queues the job
        │           Builder                 multipart upload)            (200 → 202 + job_uuid)
        │              │                       │
        │              ▼                       │
        │     temporary:// scratch ◄───────────┘
        │              │
        ▼              ▼
   dispatch_log row: (destination, package_uuid, remote_job_uuid, status, error)
```

Every dispatch — success OR failure — writes one row to
`content_graph_staging_dispatch`. Operators audit pushes at
`/admin/content/content-graph/dispatches`; click-through to the
remote's `/admin/content/content-graph/import-jobs` to track job
state on the receiver side.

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

## Bulk action

`/admin/content` → tick rows → "Send to Staging" → Apply.

Drupal shows the action's configuration form: destination picker
plus an optional note (forwarded to the remote import job listing).
Submit → one bundled package containing every selected node and its
closure → single push → message displays the remote `job_uuid`.

Closure traversal is the package builder's job, so shared
dependencies (taxonomies, media) ship once even when 20 selected
rows reference them.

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
- No retry. Transport failures are recorded; the operator decides
  whether to retry.
