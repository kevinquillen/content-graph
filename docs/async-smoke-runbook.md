# Async pipeline smoke runbook (multi-edit cycle)

Focused happy-path validation. Goal: confirm the async pipeline
handles the realistic editorial lifecycle — first push creates,
subsequent edits cut revisions, unchanged pushes resolve to
skip_identical, shared dependencies dedupe across pushes.

**Approximate time**: 45–60 minutes after setup. The
comprehensive failure-mode probes live in
`docs/async-validation-runbook.md`; this runbook covers what
actually breaks in real-world use, which is almost always the
edit-and-repush cycle.

Two environments needed: a source Drupal site and a target
Drupal site. Both with `content_graph` + `content_graph_remote`
enabled. Easiest if you've already done the §0–§1 setup in
`async-validation-runbook.md` (private filesystem, queue
runner, service-account role).

Format of each step: **Action** → **Expected** → **Watch for**
→ **Record**.

---

## 1. Multi-page first-push

Establishes the baseline. Five nodes selected for variety;
real editorial work pushes multiple things, not one.

### 1.1 Pick five nodes on the SOURCE

**Action**: choose 5 nodes that exercise different content
shapes:

- 1 with paragraphs (if available)
- 1 with media references
- 1 with taxonomy references
- 1 with multiple authors / revision history
- 1 simple (just title + body)

```bash
ddev drush --root=docroot eval '
foreach ([NID1, NID2, NID3, NID4, NID5] as $nid) {
  $n = \Drupal\node\Entity\Node::load($nid);
  echo $n->id() . " " . $n->bundle() . " " . $n->uuid() . " " . $n->label() . "\n";
}
'
```

**Record**: the five UUIDs. You'll reference them throughout.

### 1.2 Index their closures (current-revision only for speed)

**Action**:

```bash
for nid in NID1 NID2 NID3 NID4 NID5; do
  ddev drush --root=docroot cgi node $nid --closure --current-only
done
```

**Expected**: each completes with a count of indexed entities
(node + dependencies). The fifth pass should show many
"skip_identical" because shared support cast (authors, terms)
was already indexed by earlier nodes.

**Record**: total unique entities across all five (per
`drush cg:jobs` won't show this; the `cgi` output's count is
indicative but possibly over-counts).

### 1.3 Export as a chunked package

**Action**:

```bash
ddev drush --root=docroot cgxp \
  "node:UUID1,node:UUID2,node:UUID3,node:UUID4,node:UUID5" \
  --output=/tmp/first-push.zip
```

**Expected**: single zip with all five nodes + their closure.
Check `unzip -l` to see the entity breakdown.

**Watch for**: warnings about missing dependencies. Note them.

**Record**: zip size, entity count from
`unzip -p /tmp/first-push.zip manifest.json | jq '.counts'`.

### 1.4 POST to the TARGET via async with --wait

**Action**:

```bash
ddev drush --root=docroot cgia /tmp/first-push.zip \
  --remote=https://target.ddev.site \
  --user=staging-bot --password='RemotePushSecret!' \
  --async --wait \
  --request-id="smoke-first-push-$(date +%s)" \
  --note="first push, smoke test"
```

**Expected**: 202 then polls until completed. Final counts
should show:

- `created` = (5 nodes + N support entities) = the total entity
  count from §1.3
- `revised` = 0 (target is fresh)
- `skipped` = 0
- `failed` = 0

**Watch for**:

- Status stuck in queued > 60s → queue runner isn't firing on
  target
- Apply taking > 60s for ~50 entities → unusual; check target
  logs
- Any `failed` entries → stop and investigate

**Record**: total time from POST to completed, the counts.

### 1.5 Verify on the TARGET

**Action**:

```bash
# On target site:
ddev drush --root=docroot eval '
foreach (["UUID1", "UUID2", "UUID3", "UUID4", "UUID5"] as $uuid) {
  $m = \Drupal::entityTypeManager()->getStorage("node")
    ->loadByProperties(["uuid" => $uuid]);
  $n = reset($m);
  echo ($n ? $n->id() . " " . $n->label() : "NOT FOUND") . "\n";
}
'
```

**Expected**: all five nodes exist with the correct titles
matching source.

**Record**: any nodes that didn't land cleanly.

---

## 2. Edit-and-repush cycle (the core test)

This is the part that distinguishes a working pipeline from
one that just barely shipped its first apply.

### 2.1 Edit one node, push, verify create_revision

**Action** on the SOURCE:

```bash
ddev drush --root=docroot eval '
$n = \Drupal\node\Entity\Node::load(NID1);
$n->setTitle($n->label() . " (edit 1)");
$n->save();
echo "New rev: " . $n->getRevisionId() . "\n";
'
ddev drush --root=docroot cgi node NID1 --closure --current-only
ddev drush --root=docroot cgxp "node:UUID1" --output=/tmp/edit-1.zip
ddev drush --root=docroot cgia /tmp/edit-1.zip \
  --remote=https://target.ddev.site \
  --user=staging-bot --password='RemotePushSecret!' \
  --async --wait \
  --request-id="smoke-edit-1-$(date +%s)"
```

**Expected counts**:

- `created` = 0 (nothing new — node, author, terms all exist)
- `revised` = 1 (the edited node)
- `skipped` = the rest (author, terms, etc.)
- `failed` = 0

**Watch for**: revised count above 1. That would mean unrelated
entities are getting revisions, which suggests the content_hash
narrowing isn't tight enough.

**Record**: confirm exactly one revision was cut on the target.

### 2.2 Verify target's revision history

**Action** on the TARGET:

```bash
ddev drush --root=docroot eval '
$m = \Drupal::entityTypeManager()->getStorage("node")
  ->loadByProperties(["uuid" => "UUID1"]);
$n = reset($m);
echo "Current revision: " . $n->getRevisionId() . "\n";
echo "Current title: " . $n->label() . "\n";
$ids = \Drupal::entityTypeManager()->getStorage("node")
  ->revisionIds($n);
echo "All revisions: " . implode(",", $ids) . "\n";
'
```

**Expected**: 2 revisions in `$ids` (the original from first-
push, plus the new one). Current title shows the "(edit 1)"
suffix.

**Record**: count of revisions = 2.

### 2.3 Edit a different node, push, verify a new create_revision

**Action** on the SOURCE:

```bash
ddev drush --root=docroot eval '
$n = \Drupal\node\Entity\Node::load(NID2);
$n->set("body", ["value" => $n->get("body")->value . "\n\n(edit 2 added paragraph)", "format" => "basic_html"]);
$n->save();
'
ddev drush --root=docroot cgi node NID2 --closure --current-only
ddev drush --root=docroot cgxp "node:UUID2" --output=/tmp/edit-2.zip
ddev drush --root=docroot cgia /tmp/edit-2.zip \
  --remote=https://target.ddev.site \
  --user=staging-bot --password='RemotePushSecret!' \
  --async --wait
```

**Expected**: same shape as §2.1 — created=0, revised=1,
rest skipped.

**Watch for**: this exercises a different field type (body's
text_with_summary) than §2.1 (title's string). Both should
trigger the hash to change cleanly.

### 2.4 Push again with NO source changes — verify skip_identical

**Action** on the SOURCE (no edits, re-export and push):

```bash
ddev drush --root=docroot cgxp "node:UUID2" --output=/tmp/edit-2-replay.zip
ddev drush --root=docroot cgia /tmp/edit-2-replay.zip \
  --remote=https://target.ddev.site \
  --user=staging-bot --password='RemotePushSecret!' \
  --async --wait
```

**Expected**:

- `created` = 0
- `revised` = 0
- `skipped` = total entity count
- `failed` = 0

**Watch for**: any `revised` > 0 means the source's hash is
moving when content didn't change. Most likely culprit is a
volatile field (User.access timestamp, for example) that isn't
in the redactor's denylist or the provider's hashableFields()
narrowing.

**Record**: confirm 100% skip_identical. This is the
idempotency guarantee.

---

## 3. Concurrent-edit scenarios

Editorial reality: multiple editors changing different things,
pushed together.

### 3.1 Edit multiple nodes, single push

**Action** on the SOURCE:

```bash
ddev drush --root=docroot eval '
foreach ([NID1, NID2, NID3] as $nid) {
  $n = \Drupal\node\Entity\Node::load($nid);
  $n->setTitle($n->label() . " (batch edit)");
  $n->save();
}
'
for nid in NID1 NID2 NID3; do
  ddev drush --root=docroot cgi node $nid --closure --current-only
done
ddev drush --root=docroot cgxp \
  "node:UUID1,node:UUID2,node:UUID3" \
  --output=/tmp/batch-edit.zip
ddev drush --root=docroot cgia /tmp/batch-edit.zip \
  --remote=https://target.ddev.site \
  --user=staging-bot --password='RemotePushSecret!' \
  --async --wait
```

**Expected**:

- `created` = 0
- `revised` = 3
- `skipped` = the shared support entities (authors, terms)
- `failed` = 0

**Watch for**: revised count higher than 3. Common when the
batch edit accidentally touched a shared entity (e.g. all
three nodes have the same author and the author's
timestamps moved).

### 3.2 Edit a SHARED dependency, push two hosts referencing it

**Action** on the SOURCE — edit the author user, NOT the
nodes:

```bash
ddev drush --root=docroot eval '
$u = \Drupal\user\Entity\User::load(AUTHOR_UID);
$u->setEmail("changed-" . time() . "@example.test");
$u->save();
'
ddev drush --root=docroot cgi user AUTHOR_UID --closure --current-only
# Pick two nodes that have this author
ddev drush --root=docroot cgxp \
  "node:UUID1,node:UUID2" \
  --output=/tmp/shared-author.zip
ddev drush --root=docroot cgia /tmp/shared-author.zip \
  --remote=https://target.ddev.site \
  --user=staging-bot --password='RemotePushSecret!' \
  --async --wait
```

**Expected**:

- The author user: `revised` (the user's hash moved because
  mail changed)
- Both nodes: `skipped` (nodes themselves didn't change)
- Other support: `skipped`

**Watch for**:

- Both nodes showing `revised` instead of `skipped` would mean
  the nodes' hashes are computed against author's mail
  somehow, which would be a bug
- The user appearing as `create_revision` is correct for content
  changes; if it appears as `conflict`, the target's user might
  have been edited independently — investigate but this is
  arguably correct behavior

**Record**: confirm exactly one entity revised (the user).

---

## 4. Re-push idempotency under all-pushes-so-far

### 4.1 Final clean re-push verifies steady state

**Action** on the SOURCE — no edits, push all five nodes:

```bash
ddev drush --root=docroot cgxp \
  "node:UUID1,node:UUID2,node:UUID3,node:UUID4,node:UUID5" \
  --output=/tmp/final.zip
ddev drush --root=docroot cgia /tmp/final.zip \
  --remote=https://target.ddev.site \
  --user=staging-bot --password='RemotePushSecret!' \
  --async --wait \
  --request-id="smoke-final-clean-$(date +%s)"
```

**Expected**:

- `created` = 0
- `revised` = 0
- `skipped` = every entity in the closure
- `failed` = 0

**Watch for**: any non-skip outcomes. Should be a 100% no-op
apply.

---

## 5. Admin UI verification

### 5.1 Confirm the job log shows the editorial story

**Action**: browse to
`https://target.ddev.site/admin/content/content-graph/import-jobs`

**Expected**: the list shows your sequence of jobs:

1. first-push (§1.4) — counts match
2. edit-1 (§2.1) — 1 revised
3. edit-2 (§2.3) — 1 revised
4. edit-2-replay (§2.4) — all skipped
5. batch-edit (§3.1) — 3 revised
6. shared-author (§3.2) — 1 revised
7. final-clean (§4.1) — all skipped

**Watch for**: any failed jobs in the list. The narrative
should read as the editorial workflow it represents.

**Record**: a screenshot of the admin page is a great audit
artifact.

---

## 6. Cleanup

### 6.1 Clear caches on both sides

```bash
ddev drush --root=docroot cr   # both source and target
```

### 6.2 Remove temp packages

```bash
rm /tmp/first-push.zip /tmp/edit-*.zip /tmp/batch-edit.zip \
   /tmp/shared-author.zip /tmp/final.zip
```

### 6.3 Optional: revert the source edits

Only if you want to leave the source in pre-test state.
Typically not necessary — the edits are realistic editorial
changes and can stay.

---

## Done criteria

Pipeline is smoke-validated when all of these are true:

- §1: first push of 5 nodes lands cleanly on target with counts
  matching expectations
- §2.1: editing a node and re-pushing produces exactly 1
  revised, target has 2 revisions
- §2.3: editing a different field type also produces exactly 1
  revised
- §2.4: re-pushing with no source changes shows 100%
  skip_identical (idempotency)
- §3.1: batch editing 3 nodes pushes 3 revisions in one apply
- §3.2: editing a shared dependency revises the dependency only,
  not the hosts that reference it
- §4.1: full re-push after all edits is a 100% no-op apply
- §5.1: admin UI tells the editorial story cleanly

Failures here are the bugs that matter most for real editor
workflows. If §2.4 or §3.2 misbehave, the pipeline appears to
work but pushes are noisier than they should be — operators will
notice the wasted revisions and lose trust.

If anything breaks, capture findings into `docs/follow-ups.md`
under §1 (open commitments) and address before "Send to Staging"
UI work begins.
