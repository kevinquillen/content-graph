# Async pipeline real-site validation runbook

Step-through checklist for exercising the async import pipeline
end-to-end against real environments. Estimated time: half a day
for the full pass, an hour for the smoke section.

Goal: prove the pipeline works as advertised in code on actual
Drupal installs before building "Send to Staging" UX on top.

Each section has:

- **Action** — exactly what to do
- **Expected** — what should happen
- **Watch for** — subtle correctness signals
- **Record** — what to write down for the validation report

---

## 0. Prerequisites

You need two environments:

- **Source**: the site that will export packages and POST them.
  Easiest: the content_graph dev environment OR CVENT (the
  copy with `content_graph` already installed under
  `docroot/modules/custom/`).
- **Target**: the site that will receive packages. Either a
  fresh DDEV stack, a second clone of the source, or any
  existing Drupal install with content_graph deployed.

If you only have one environment, you can still run most of this
by treating localhost as both source and target — the pipeline
doesn't care, only the basic-auth credentials need to differ from
your local logged-in session.

---

## 1. Setup

### 1.1 Deploy the module to both environments

**Action**: copy or symlink `content_graph` to both sites'
`docroot/modules/custom/content_graph/` directory. Enable on both:

```bash
ddev drush --root=docroot pm:enable content_graph content_graph_remote -y
```

**Expected**: both modules install without error. The install hook
creates the schema tables.

**Watch for**: errors mentioning missing services — usually means
a stale plugin cache; `drush cr` fixes.

**Record**: site versions (`drush status`), Drupal core version,
PHP version on each side.

### 1.2 Run database updates

**Action** on **both** sites:

```bash
ddev drush --root=docroot updb -y
```

**Expected**: `content_graph_update_10003` (and any earlier
pending updates) execute cleanly. The
`content_graph_import_job` table now exists.

**Watch for**: any "table already exists" warnings — that's fine
on a fresh install but suggests state from a prior partial
install if seen on what should be a clean target.

**Record**: which updates ran and exit codes.

### 1.3 Create the receiver service account on the TARGET

**Action** on the target only:

```bash
ddev drush --root=docroot role:create staging_receiver "Staging Receiver"
ddev drush --root=docroot role:perm:add staging_receiver "apply content graph imports"
ddev drush --root=docroot user:create staging-bot --mail=staging-bot@example.com --password='RemotePushSecret!'
ddev drush --root=docroot user:role:add staging_receiver staging-bot
```

**Expected**: role created, permission granted, user created and
assigned the role.

**Watch for**: a "permission does not exist" error usually means
content_graph isn't fully installed on the target; rerun
`drush pm:enable content_graph_remote -y` and `drush cr`.

### 1.4 Configure the queue runner on the TARGET

**Action**: pick one and confirm it fires:

```bash
# Option A — test-only foreground worker (run this in a separate terminal)
ddev drush --root=docroot queue:run content_graph_import --lease=3600

# Option B — production-shaped via cron (Linux/macOS host crontab)
* * * * * cd /path/to/ddev/project && ddev drush --root=docroot queue:run content_graph_import --lease=3600

# Option C — DDEV-native (if you've set up a hooks-based cron)
# Check your existing DDEV cron config and ensure it covers this queue.
```

**Expected**: command runs without error even when the queue is
empty. Subsequent runs (after we enqueue a job) pop and process
items.

**Watch for**: "queue not found" — means the dispatcher hasn't
been invoked yet to create the queue. Normal on first run; it's
auto-created by the controller on first POST.

**Record**: which cadence option you chose. Tests later will rely
on you knowing how soon the queue runner fires after you POST.

### 1.5 Verify private:// is writable on the TARGET

**Action**:

```bash
ddev drush --root=docroot eval '
$path = \Drupal\Core\StreamWrapper\PrivateStream::basePath();
echo "Private path: $path\n";
echo "Exists: " . (is_dir($path) ? "yes" : "NO") . "\n";
echo "Writable: " . (is_writable($path) ? "yes" : "NO") . "\n";
'
```

**Expected**: path resolves, exists, and is writable by the
PHP-FPM user.

**Watch for**: "Private path:" empty — `file_private_path` isn't
set in `settings.php`. Set it before continuing:

```php
$settings['file_private_path'] = '/var/www/html/private';
```

(plus create the directory and chown to the web user).

---

## 2. Smoke — single happy-path push

The minimum-viable validation: one node, one POST, one apply,
exit clean.

### 2.1 Pick a small node on the SOURCE

**Action**: choose a simple node — an article with a title and a
body, no paragraph trees. Note its UUID.

```bash
ddev drush --root=docroot eval '
$node = \Drupal\node\Entity\Node::load(NID_HERE);
echo "UUID: " . $node->uuid() . "\n";
echo "Bundle: " . $node->bundle() . "\n";
echo "Title: " . $node->label() . "\n";
'
```

**Record**: the UUID. You'll use it throughout the rest of this
test.

### 2.2 Index its closure

**Action**:

```bash
ddev drush --root=docroot cgi node NID_HERE --closure --current-only
```

**Expected**: success message with N entities indexed. For a
trivial article this should be a small number (node + author +
maybe a taxonomy term or two).

**Watch for**: errors about missing rehydrators or unclaimed
entity types — they should not block indexing, only warn.

### 2.3 Export the package

**Action**:

```bash
ddev drush --root=docroot cgxp node:UUID_HERE --output=/tmp/smoke.zip
```

**Expected**: zip file created. Size depends on content but
should be small (KBs).

**Watch for**: warnings about missing or unresolved dependencies
in the export output. Note them.

**Record**: the zip size and the manifest's entity count.
Inspect quickly:

```bash
unzip -p /tmp/smoke.zip manifest.json | jq '.counts'
```

### 2.4 POST it to the TARGET asynchronously

**Action** from the source:

```bash
ddev drush --root=docroot cgia /tmp/smoke.zip \
  --remote=https://target.ddev.site \
  --user=staging-bot \
  --password='RemotePushSecret!' \
  --async \
  --wait \
  --poll-interval=2
```

**Expected**: command prints `Job: <uuid>`, `Status: <url>`,
then polls. After the queue runner fires (within your configured
cadence) the status flips to `processing`, then `completed`.
Final output shows counts.

**Watch for**:

- `Remote returned non-JSON body` — usually means the target
  threw a PHP error; check `drush watchdog:show` on the target
  for the actual exception
- `replay_window_exceeded` — clocks are >10 min apart between
  source and target; fix NTP or bump the window
- The job stuck in `queued` for more than a minute means the
  queue runner isn't firing; verify your §1.4 setup is actually
  ticking

**Record**: total elapsed time from POST to terminal, the final
counts, any warnings in the report.

### 2.5 Verify the apply landed

**Action** on the TARGET:

```bash
ddev drush --root=docroot eval '
$matches = \Drupal::entityTypeManager()->getStorage("node")->loadByProperties(["uuid" => "UUID_HERE"]);
$node = reset($matches);
if ($node) {
  echo "Found: " . $node->label() . " (local id: " . $node->id() . ")\n";
} else {
  echo "NOT FOUND\n";
}
'
```

**Expected**: the node exists on the target with the same UUID
but a local ID assigned by the target. Title matches source.

### 2.6 Check the admin UI

**Action**: in a browser, on the target:
`https://target.ddev.site/admin/content/content-graph/import-jobs`

**Expected**: a table showing the job we just applied, with
status `completed`, the operator UUID, package size, received
timestamp.

**Watch for**: per-row data missing (NULL operator, broken
timestamp formatting) — note exactly which.

**If smoke passes**: proceed. If anything in §2 broke, stop and
investigate before continuing — every subsequent test depends on
the smoke path working.

---

## 3. Idempotency and dedup

### 3.1 Re-apply the same package

**Action**: run the §2.4 command again with the SAME zip file
and the SAME `--request-id` flag (pick any stable string).

```bash
ddev drush --root=docroot cgia /tmp/smoke.zip --remote=... \
  --user=... --password=... --async --wait \
  --request-id="validation-test-001"
```

**Expected first run**: 202 + queued + processed + completed.
**Expected second run**: 200 (not 202) returned for the POST,
same `job_uuid` as the first run. No new queue item.

**Watch for**: a second `job_uuid` appearing in `cgj` — means
dedup is broken.

**Record**: confirm same job_uuid both runs.

### 3.2 Re-apply with NO request_id

**Action**: same package, no `--request-id`:

```bash
ddev drush --root=docroot cgia /tmp/smoke.zip --remote=... \
  --user=... --password=... --async --wait
```

**Expected**: 202 with a NEW job_uuid (opt-out of dedup). On
apply, every entity resolves to `skip_identical` because the
target already has them.

**Watch for**: any `create_revision` or `failed` entries in the
report — should be all skips since the content is identical.

**Record**: count breakdown from the report.

---

## 4. Failure-mode probes

### 4.1 SHA-256 mismatch

**Action**: hand-craft a POST with a wrong sha256. From the
source:

```bash
ddev drush --root=docroot eval '
$client = \Drupal::service("content_graph.import.async.remote_client");
try {
  $client->postAsync(
    packagePath: "/tmp/smoke.zip",
    remoteBaseUrl: "https://target.ddev.site",
    username: "staging-bot",
    password: "RemotePushSecret!",
    // Override the inferred sha256 — easier via reflection or by
    // editing the client temporarily. Or just manually curl with
    // a wrong package_sha256 field.
  );
} catch (\Throwable $e) {
  echo $e->getMessage();
}
'
```

OR with curl (more direct):

```bash
curl -X POST https://target.ddev.site/content-graph/import-async \
  -u staging-bot:RemotePushSecret! \
  -F "package=@/tmp/smoke.zip" \
  -F "package_sha256=0000000000000000000000000000000000000000000000000000000000000000" \
  -F "request_timestamp=$(date +%s)"
```

**Expected**: HTTP 422 with `error: sha256_mismatch`.

**Watch for**: 200/202 — that would mean the validator isn't
checking. Critical to catch here.

### 4.2 Timestamp outside replay window

**Action**: post with a timestamp 1 hour in the past:

```bash
curl -X POST https://target.ddev.site/content-graph/import-async \
  -u staging-bot:RemotePushSecret! \
  -F "package=@/tmp/smoke.zip" \
  -F "package_sha256=$(sha256sum /tmp/smoke.zip | cut -d' ' -f1)" \
  -F "request_timestamp=$(($(date +%s) - 3600))"
```

**Expected**: HTTP 422 with `error: replay_window_exceeded`.

### 4.3 Wrong status_token on a real job

**Action**: POST a real package, then poll its status with the
wrong token:

```bash
curl https://target.ddev.site/content-graph/import-job/REAL_JOB_UUID \
  -H "X-Content-Graph-Status-Token: 0000000000000000000000000000000000000000000000000000000000000000"
```

**Expected**: HTTP 403 with `error: forbidden`. Response shape
must NOT reveal whether the uuid was valid.

**Watch for**: a 404 (which would mean we leak "uuid exists" via
the response code).

### 4.4 Cancel a queued job before it processes

**Action**: POST a package WITHOUT `--wait`, immediately try to
cancel:

```bash
# Source — POST and capture the job_uuid
ddev drush --root=docroot cgia /tmp/smoke.zip --remote=... \
  --user=... --password=... --async

# Capture the printed Job: <uuid>, then:
ddev drush --root=docroot cg:job-cancel JOB_UUID \
  --remote=... --user=... --password=...
```

**Expected**: cancel returns success. Status reads as `failed`
with `failure_kind: cancelled`. Queue worker never picks the
item up (or picks it up, sees terminal status, skips).

**Watch for**: race where the worker grabs the item between
POST and cancel — cancel returns 409. That's correct behavior;
just note it happened.

### 4.5 Cancel a processing job

**Action**: POST + wait until status is `processing`, then try
to cancel.

**Expected**: HTTP 409 with `error: not_cancellable`. v1 doesn't
support mid-job cancel.

---

## 5. Worker recovery probes

### 5.1 Worker crash mid-apply

**Action**: this is the trickiest probe. Two approaches:

**Approach A — manual interrupt:**

1. POST a package that will take a few seconds to apply (a node
   with 50+ paragraphs is good)
2. Watch for status to flip to `processing` (admin UI or
   `drush cg:jobs`)
3. While processing, kill the worker process:
   ```bash
   pkill -f "queue:run content_graph_import"
   ```
4. Wait for the next cron tick to run hook_cron (or force it):
   ```bash
   ddev drush --root=docroot cron
   ```

**Expected**: the job's status changes from `processing` to
`failed` with `failure_kind: stale_processing` after the
configured `processing_stale_seconds` (default 1 hour).

For the test you may want to lower the threshold temporarily:

```bash
ddev drush --root=docroot config:set \
  content_graph.async processing_stale_seconds 60
```

Then wait 60 seconds and run `drush cron`.

**Expected after cron**: the parked zip in
`private://content-graph/jobs/{uuid}.zip` is deleted.

**Record**: time from kill to recovery, whether the parked zip
was cleaned up.

### 5.2 Retention purge

**Action**: lower retention to 60 seconds, complete a job, wait,
run cron:

```bash
ddev drush --root=docroot config:set \
  content_graph.async job_retention_seconds 60

# Complete a job via §2 flow, wait 90 seconds, then:
ddev drush --root=docroot cron
ddev drush --root=docroot cg:jobs --limit=20
```

**Expected**: the completed job no longer appears in the list.
Row purged from the table.

**Don't forget**: reset retention after the test:

```bash
ddev drush --root=docroot config:set \
  content_graph.async job_retention_seconds 2592000
```

---

## 6. Validator security probes

### 6.1 Zip-bomb pre-extraction defense

**Action**: build a synthetic high-compression-ratio zip:

```bash
# 50 MB of zeros compresses to a tiny zip — exceeds 1000:1 ratio
dd if=/dev/zero of=/tmp/bomb.bin bs=1M count=50
zip /tmp/bomb.zip /tmp/bomb.bin
ls -lh /tmp/bomb.zip   # should be ~50 KB

# This isn't a valid content_graph package, but POST it to confirm
# the validator catches the ratio before extracting:
curl -X POST https://target.ddev.site/content-graph/import-async \
  -u staging-bot:RemotePushSecret! \
  -F "package=@/tmp/bomb.zip" \
  -F "package_sha256=$(sha256sum /tmp/bomb.zip | cut -d' ' -f1)" \
  -F "request_timestamp=$(date +%s)"
```

**Expected**: The POST itself may succeed (202) since size
validation happens at apply time, not receive. Then when the
worker processes the item, the validator rejects with
"compression ratio" error. Job marked failed.

**Watch for**: long apply time — that would indicate the
validator extracted the bomb before rejecting it, which is what
the §3 commitment is supposed to prevent.

### 6.2 Path traversal in entity URI

**Action**: construct a package with a malicious file entity URI.
Easiest via a quick script (this is contrived and only worth
doing if you want to be thorough):

```bash
# Inside a known-good package zip, replace one entity payload
# with a bad URI. Skip if you've already manually tested the
# kernel test path — it covers the same ground.
```

**Expected**: validator surfaces `unsafe URI` error.

(This is exercised in `PackageValidatorTest` — manual probe is
optional unless something looks fishy on the kernel test side.)

---

## 7. Operational verification

### 7.1 Admin UI under realistic load

**Action**: POST 10–20 jobs in quick succession (script the §2.4
flow in a loop with different request_ids). Then load the admin
UI.

**Expected**: table renders all jobs, newest first, no broken
formatting, no timeouts. Filter via `?status=queued` and
`?operator={uuid}` should narrow results correctly.

**Record**: page render time at 20 rows. Note any UI nits
(broken column widths, garbled timestamps, etc.).

### 7.2 Drush listing

**Action**:

```bash
ddev drush --root=docroot cg:jobs
ddev drush --root=docroot cg:jobs --status=completed --limit=5
ddev drush --root=docroot cg:jobs --status=failed
```

**Expected**: tables with the same data the admin UI shows.
Filters work.

### 7.3 Logs

**Action**:

```bash
ddev drush --root=docroot watchdog:show --filter=content_graph_async --count=20
```

**Expected**: log entries for each consume invocation, retention
pass, and any errors. Sanity-check that status_token does NOT
appear in any log line.

**Watch for**: `Async consume: job X completed` for each
processed job, `Async retention pass: stale_recovered=...,
purged=...` from cron ticks.

---

## 8. Post-test cleanup + observations

### 8.1 Reset any temporarily-lowered config

```bash
ddev drush --root=docroot config:set \
  content_graph.async processing_stale_seconds 3600
ddev drush --root=docroot config:set \
  content_graph.async job_retention_seconds 2592000
```

### 8.2 Capture findings

For each section above, write down:

- **Passed cleanly**: ✓
- **Passed with caveats**: ✓ + what was odd
- **Failed**: what broke, expected vs actual, log excerpts

Add anything unexpected to `docs/follow-ups.md` as a new entry
under §1 (open commitments) so we don't lose it.

### 8.3 Files to keep / delete

- `/tmp/smoke.zip` and other test packages: delete
- `~/.cg-jobs/` cache directory on the source: keep until you're
  done testing, then delete with `rm -rf ~/.cg-jobs/`
- Parked zips in target's `private://content-graph/jobs/`: should
  be auto-cleaned by the worker; sanity check the dir is empty

---

## Done criteria

Pipeline is considered real-site validated when:

- §2 smoke path completes end-to-end on a representative content
  shape (at minimum an article; ideally a paragraphs-heavy node
  like CVENT NID 83551)
- §3 idempotency probes both pass
- §4.1–4.5 failure modes all surface their documented error
  responses
- §5 worker-recovery probes show stale recovery flips and
  retention purge clean up correctly
- §6.1 zip-bomb probe rejects pre-extraction (not after)
- §7 admin UI + drush list render without errors

Once that's all green, "Send to Staging" UX work can sit on top
with confidence the foundation holds.
