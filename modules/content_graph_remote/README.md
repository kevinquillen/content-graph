# Content Graph Remote

> **Experimental.** Its routes, configuration, permissions and stored data
> may change between releases without an upgrade path. See
> [Experimental parts](../../README.md#experimental-parts).

HTTP receiver and admin surface for inbound promotion packages.
Provides both the synchronous endpoint (legacy, fine for small
payloads) and the async pipeline (recommended for editor-driven
"Send to Staging" workflows and any payload over a few MB).

## What it adds

| Route | Method | Purpose |
|---|---|---|
| `/content-graph/import` | POST | Sync apply — blocks the HTTP request until the apply finishes |
| `/content-graph/import-async` | POST | Streams upload to private://, enqueues job, returns 202 immediately |
| `/content-graph/import-job/{uuid}` | GET | Polls job status via X-Content-Graph-Status-Token header |
| `/content-graph/import-job/{uuid}` | DELETE | Cancels queued jobs (no effect on processing or terminal) |
| `/admin/content/content-graph/import-jobs` | GET | Admin listing of recent inbound jobs |

## Operator setup

The async pipeline has more moving parts than the sync endpoint.
You must configure each piece correctly or jobs silently sit in
queued forever.

### 1. Private filesystem

Inbound zips are parked under `private://content-graph/jobs/{uuid}.zip`
until the worker consumes them. You must set `file_private_path`
to a writable directory:

```php
// In settings.php (preferred over UI for stability):
$settings['file_private_path'] = '/var/www/private';
```

Then make sure the directory exists, is writable by the PHP-FPM
user, and is OUTSIDE the public webroot. The POST endpoint
returns 503 `private_filesystem_unavailable` if private:// can't
be resolved.

### 2. PHP / web server upload caps

The async POST streams the upload via Symfony's UploadedFile, which
uses PHP's standard file upload mechanism. PHP, nginx/Apache, and
any upstream load balancer or CDN all need to allow the package
size you intend to push.

**PHP (php.ini or per-pool config):**

```ini
upload_max_filesize = 200M
post_max_size       = 220M     ; somewhat larger than upload_max_filesize
memory_limit        = 256M     ; streams to a temp file, not held in RAM
max_execution_time  = 60       ; just for the receive; apply runs in the worker
```

**nginx:**

```nginx
client_max_body_size 220M;
client_body_timeout  120s;     ; for slow upstream links
```

**Cloud LBs / CDNs:**

- AWS ALB: unbounded body by default, but each connection has an
  idle timeout (default 60s); raise to 300s for the receive
  endpoint.
- Cloudflare: 100 MB body cap on free tier, 500 MB on Enterprise.
  If you need bigger, use a non-CDN hostname for the import
  endpoint.
- Azure Application Gateway: default 4 GB, no usual concern.
- Acquia Cloud: 100 MB per request by default; contact support to raise.

If you adopted ADR 0001 (out-of-band asset transfer), your actual
async POSTs will be small (typically <5 MB regardless of media
weight). The above caps are still worth setting generously because
the cost is zero and the gotcha when you miss it is painful.

### 3. Queue runner

The async POST enqueues a `content_graph_import` queue item. The
queue worker plugin processes one item per `drush queue:run`
invocation. **You must arrange for queue:run to fire regularly** —
Drupal's default cron (every 3 hours) is too slow for editor
workflows.

#### Option A: systemd timer (recommended for self-hosted)

Create `/etc/systemd/system/content-graph-queue.service`:

```ini
[Unit]
Description=Content Graph async import worker

[Service]
Type=oneshot
User=www-data
WorkingDirectory=/var/www/drupal/docroot
ExecStart=/var/www/drupal/vendor/bin/drush queue:run \
    content_graph_import --lease=3600
# Long lease (1h) because apply transactions on big packages may
# take minutes. Drupal Queue API will reclaim the item only if
# this worker dies AND the lease expires AND the next worker
# attempts a claim — three layered conditions, all expected on
# graceful operation.
```

And `/etc/systemd/system/content-graph-queue.timer`:

```ini
[Unit]
Description=Content Graph async import worker timer

[Timer]
# Fire every minute. Aligned to wall-clock so two workers don't
# accidentally fire in parallel within the same minute.
OnCalendar=*:0/1
AccuracySec=1s
Persistent=true

[Install]
WantedBy=timers.target
```

Enable:

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now content-graph-queue.timer
sudo systemctl list-timers content-graph-queue.timer
```

#### Option B: cron

```cron
DRUSH=/var/www/drupal/vendor/bin/drush
DRUPAL=/var/www/drupal/docroot
* * * * * cd $DRUPAL && $DRUSH queue:run content_graph_import --lease=3600
```

#### Option C: managed-hosting cron-like

Acquia Cloud / Pantheon / Platform.sh: configure a cron job firing
every minute with the same command. Each provider has its own
config surface; consult their docs.

**Single-worker semantics in v1.** Running multiple parallel queue
workers is not supported and may race even with the SELECT FOR
UPDATE defenses — see `docs/decisions/0002-async-pipeline-security-
posture.md`. If you need parallel apply throughput, that's a
separate roadmap item.

### 4. Drupal cron

`hook_cron` does the async retention pass: marks stuck-processing
jobs as failed (worker crash recovery) and purges old terminal
rows. Drupal core's default cron cadence (every 3 hours) is fine
for retention — operators don't need this to fire frequently.

Confirm cron is firing:

```bash
drush cron
```

Or check Drupal's admin UI under Reports → Status report.

### 5. Permission grant

The `apply content graph imports` permission is admin-grade.
Default install grants it to no role. You must explicitly grant
it to the role that should be able to receive content pushes —
typically a dedicated service-account role rather than `editor`
or `administrator`.

```bash
drush role:create staging_receiver "Staging Receiver"
drush role:perm:add staging_receiver "apply content graph imports"
drush user:create staging-bot \
  --mail=staging-bot@example.com \
  --password="$STAGING_BOT_PASSWORD"
drush user:role:add staging_receiver staging-bot
```

## Configuration

`content_graph.async` config object controls the async pipeline.
Defaults are in `config/install/content_graph.async.yml`; tune via:

```bash
drush config:set content_graph.async job_retention_seconds 0   # keep job rows
```

Only the keys marked enforced below are read today. The others are
installed with the module but not yet wired in: there is no size cap or
per-operator quota on async uploads beyond PHP's and the web server's own
upload limits, a job is attempted at most 3 times, and the replay window
is fixed at 10 minutes. Setting them has no effect.

| Key | Default | Enforced | What it controls |
|---|---|---|---|
| `job_retention_seconds` | 2592000 (30d) | yes | Terminal rows deleted after this age; `0` keeps them |
| `processing_stale_seconds` | 3600 (1h) | yes | Stuck processing flips to stale_processing |
| `max_package_bytes` | 209715200 (200 MB) | no | Inbound size cap |
| `operator_quota_pending` | 10 | no | Per-operator pending job ceiling |
| `operator_quota_disk_bytes` | 2147483648 (2 GB) | no | Per-operator disk ceiling |
| `replay_window_seconds` | 600 (10 min) | no | request_timestamp acceptance window |
| `max_attempts` | 3 | no | Consumer retry cap before attempts_exhausted |
| `package_max_file_count` | 50000 | yes | Maximum entries per zip (zip-bomb defense) |
| `package_max_compression_ratio` | 1000 | yes | Maximum compression ratio per entry (zip-bomb defense) |
| `package_max_control_file_bytes` | 134217728 (128 MiB) | yes | Maximum inflated size of manifest, graph, checksums and assets index |
| `package_max_entity_file_bytes` | 33554432 (32 MiB) | yes | Maximum inflated size of one entity payload |

### Do I need to raise these caps?

**Almost certainly no.** The caps are sized so legitimate workloads
never touch them. If you're bumping into one, the answer is usually
"chunk the export," not "raise the cap":

- **Hitting `max_package_bytes` (200 MB)**: ADR 0001 says asset
  bytes transfer out-of-band. If a single POST is approaching 200
  MB, assets are being inlined somewhere — fix the export, not the
  cap.
- **Hitting `package_max_file_count` (50,000)**: an apply
  transaction with 50K+ entities will lock the target's content
  tables for minutes regardless of the cap. Chunk via
  `cgxp --all --chunk-size=5000` so the apply commits incrementally
  and other writers don't queue behind it.
- **Hitting `package_max_compression_ratio` (1000:1)**: structurally
  unreachable for legitimate content. JSON tops out around 20:1;
  even highly compressible binary tops out around 100:1. Hitting
  this means something is wrong with the package shape — investigate
  before raising.

The caps exist so a misconfigured or malicious package becomes loud
instead of silent. Treat any "raise the cap" instinct as a smell;
the right fix is usually upstream.

## Operator workflow

### Push from source site, wait for completion

```bash
drush cgxp node:abc-uuid --output=/tmp/promotion.zip

drush cgia /tmp/promotion.zip \
  --remote=https://target.example.com \
  --user=staging-bot \
  --password="$STAGING_BOT_PASSWORD" \
  --async \
  --wait
```

`--async --wait` POSTs the zip, caches the status_token under
`~/.cg-jobs/{uuid}.json`, then polls every 5s (override via
`--poll-interval`) until the job reaches a terminal state. Exits
0 on completed, 1 on failed.

### Push and walk away

```bash
drush cgia /tmp/promotion.zip --remote=https://target.example.com \
  --user=staging-bot --password="$STAGING_BOT_PASSWORD" --async
```

Without `--wait`, the command returns as soon as the 202 lands.
Prints the job UUID and status URL. Cache the ticket locally for
later status / cancel commands.

### Check status later

```bash
drush content-graph:job-status 7c1f-… --remote=https://target.example.com
```

Reads the cached ticket from `~/.cg-jobs/{uuid}.json` for the
token. If the cache is gone (or you're checking from a different
machine), pass `--status-token=…` explicitly. Exits 0 unless the
job is in the failed state.

### Cancel a queued job

```bash
drush content-graph:job-cancel 7c1f-… \
  --remote=https://target.example.com \
  --user=staging-bot --password="$STAGING_BOT_PASSWORD"
```

Only cancellable while the job is still queued. Once a worker
claims it, mid-job cancellation is not supported in v1 — let it
finish or fail.

### Inspect this site's inbound jobs

On the target site:

```bash
drush content-graph:jobs --status=failed --limit=20
```

Or use the admin UI at
`/admin/content/content-graph/import-jobs`.

### Idempotent pushes via request_id

If your automation might POST the same package more than once
(retries on a flaky link, restarted CI run, double-click in an
editor UI), supply a stable `--request-id`:

```bash
drush cgia /tmp/promotion.zip --remote=… --user=… --password=… \
  --async --request-id="release-2026-05-28-build-1234"
```

The first POST with that request_id creates the job; subsequent
POSTs with the same request_id return the original job_uuid
without re-queueing. The dedup guarantee holds across the
configured replay window even when the source's previous response
was lost.

## Asset transfer

Per `docs/decisions/0001-out-of-band-asset-transfer.md`, package
zips carry asset **metadata** (URI, sha256, size, mime) — not
binary bytes. The async POST stays small regardless of media
weight.

Sync the actual asset bytes between source and target via your
existing infrastructure:

```bash
# Example: rsync filesystem replication for a self-hosted setup.
rsync -av --delete /var/www/drupal/web/sites/default/files/ \
  staging.example.com:/var/www/drupal/web/sites/default/files/
```

Cloud platforms have native tooling for this:

- **Acquia Cloud**: `acli pull:files` / `acli push:files`
- **Pantheon**: `terminus env:clone-content`
- **Platform.sh**: `platform mount:download` / `platform mount:upload`
- **AWS S3-backed**: cross-region replication / `aws s3 sync`

The apply side verifies the asset exists on the target's
filesystem and matches the recorded sha256 before binding the File
entity. Missing or mismatched assets surface as a per-entity
warning in the report; the rest of the apply continues.

## Security model — at a glance

Full detail in `docs/decisions/0002-async-pipeline-security-
posture.md`. The runtime guarantees enforced in code:

- **Roles never cross.** Incoming User payloads have their `roles`
  field discarded at the apply boundary. Privilege escalation via
  content push is not possible.
- **Status_token is hash_equals'd**, never logged, never echoed
  from the status endpoint.
- **Replay-protected** via a `request_timestamp` field outside the
  configured window → 422 reject.
- **Idempotent** via the unique `request_id` index on the job
  table.
- **operator_uuid is audit-only**; `received_by_uid` (the Drupal
  user authenticated by the POST) is the authoritative auth
  principal.

## Troubleshooting

### Jobs stay in `queued` forever

Queue runner isn't firing. Check `drush queue:list` for the
`content_graph_import` queue; the "Pending" column should drop
when items are processed.

```bash
# Manual one-shot to confirm processing:
drush queue:run content_graph_import --lease=3600

# Then check the admin UI or:
drush content-graph:jobs --limit=5
```

### Jobs stuck in `processing`

Worker probably crashed mid-apply. `hook_cron` will flip them to
`failed` with `failure_kind=stale_processing` after
`processing_stale_seconds`. To recover manually:

```bash
drush cron       # runs hook_cron once, including retention pass
```

The applier's transaction rolled back at crash time, so the
target's content is in its pre-apply state. The parked zip is
deleted by the retention pass.

### 422 sha256_mismatch on every POST

The source is computing sha256 over the wrong bytes (likely
include / exclude file metadata mismatch) or there's something
mangling the upload at the transport layer. Check the source's
hash matches the target's recomputation:

```bash
sha256sum /tmp/promotion.zip
# vs the target's log line for the failed POST.
```

### 422 replay_window_exceeded

Source's clock is more than 10 min off the target's. Run NTP on
both sides. If you genuinely need a wider window (cross-region
deploy with known clock skew), raise:

```bash
drush config:set content_graph.async replay_window_seconds 1800
```

### Disk usage grows without bound

Stale-processing recovery should be cleaning up; if it isn't,
hook_cron isn't firing or the FileSystem service can't delete the
parked zips. Check Drupal's logs (`drush watchdog:show
--filter=content_graph_async`) for "failed to delete parked zip"
entries — typically a permission issue.

```bash
# Confirm cron is running:
drush cron

# Confirm the parking dir is writable:
ls -ld $(drush eval 'echo \Drupal\Core\StreamWrapper\PrivateStream::basePath();')/content-graph/jobs
```
