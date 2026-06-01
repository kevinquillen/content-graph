# Drupal Canvas real-site validation runbook

End-to-end validation for `content_graph_canvas` against real
Canvas content. Goal: prove that a `canvas_page` + its components
+ the media + every entity reference embedded in `inputs` JSON
round-trip across two Canvas-enabled Drupal sites, with all
rendering intact post-import.

**Approximate time**: 45–75 minutes after setup. Canvas
validation is slightly lighter than Site Studio because there's
no `cohesion:rebuild` equivalent — Canvas renders directly from
the structured field items.

## Prerequisites

Source environment: a Canvas-enabled Drupal site with content.
The drupalcms 2.1 install at `~/Projects/drupalcms` is the
canonical test bed; the runbook references its page IDs (1–7)
but any Canvas site works.

Target environment: a second Drupal CMS install with:

- `content_graph` + `content_graph_remote` + `content_graph_canvas`
- Drupal Canvas (`canvas` module) installed at the same version
  as source
- The **same Canvas config** as source — Component, Pattern,
  BrandKit, JavaScriptComponent, AssetLibrary, ContentTemplate,
  text_format, etc. — synced via `drush cim` BEFORE this runbook
  runs
- The same canvas_page bundle config + any custom node types

The Canvas config dependency is real and the most common reason
content_graph round-trips look "applied but broken." See the
Canvas submodule README's "Config dependency: deploy components
FIRST" section. This runbook assumes that's done.

## Two-site setup options

| Option | Source | Target | Use when |
|---|---|---|---|
| **A** | drupalcms install | Fresh DDEV clone | Cleanest; verifies "fresh-target" behavior |
| **B** | drupalcms install | DB backup of same install, restored to a second instance | Realistic stage→prod |
| **C** | drupalcms install | Same instance with content wiped | Cheapest; doesn't catch cross-instance bugs |

Pick A or B for real validation. C is for smoke-checking the
mechanics during dev.

---

## 0. Pre-flight verification

Before touching content, confirm both sides agree on Canvas
config.

### 0.1 Same Component machine IDs on both sides

**Action**:

```bash
# On source:
ddev drush --root=docroot eval '
$components = \Drupal::entityTypeManager()->getStorage("component")
  ->loadMultiple();
foreach ($components as $c) echo $c->id() . "\n";
' | sort > /tmp/source-components.txt

# On target (same command):
ddev drush --root=docroot eval '... (same as above) ...' \
  | sort > /tmp/target-components.txt

diff /tmp/source-components.txt /tmp/target-components.txt
```

**Expected**: empty diff. Same Component machine IDs on both
sides (e.g. `sdc.haven_theme.heading`, `sdc.haven_theme.hero-side-by-side`,
`block.views_block.blog-latest`, etc.).

**Watch for**: missing components on target. Run `drush cim` on
target before continuing. If a component is missing, every
canvas_page that references it will render broken on target —
this is what makes the pre-flight check load-bearing.

### 0.2 Same Pattern / JavaScriptComponent / BrandKit / AssetLibrary

```bash
# Both sides:
ddev drush --root=docroot eval '
$types = ["pattern", "javascript_component", "brand_kit", "asset_library", "content_template"];
foreach ($types as $type) {
  if (!\Drupal::entityTypeManager()->hasDefinition($type)) continue;
  $ids = array_keys(\Drupal::entityTypeManager()->getStorage($type)->loadMultiple());
  if (!$ids) continue;
  echo "$type: " . implode(", ", $ids) . "\n";
}
'
```

**Expected**: same machine IDs across both sides. Differences
indicate missing config that content references.

### 0.3 Same text_format config

Canvas's `text_long` props carry a format reference (e.g.
`canvas_html_block`). Missing on target → text renders as
plain HTML with stripped tags.

```bash
# Both sides:
ddev drush --root=docroot eval '
$formats = array_keys(\Drupal::entityTypeManager()->getStorage("filter_format")->loadMultiple());
echo implode(",", $formats) . "\n";
' | sort
```

**Expected**: at least every format your canvas_page text props
reference (commonly `canvas_html_block`, `basic_html`).

### 0.4 Same canvas_page bundle / fields

```bash
# Both sides:
ddev drush --root=docroot eval '
$def = \Drupal::entityTypeManager()->getDefinition("canvas_page");
echo "Bundle entity type: " . ($def->getBundleEntityType() ?? "(none, single bundle)") . "\n";
$fields = \Drupal::service("entity_field.manager")->getFieldDefinitions("canvas_page", "canvas_page");
foreach ($fields as $name => $f) {
  if ($f->isComputed()) continue;
  echo "  $name [" . $f->getType() . "]\n";
}
'
```

**Expected**: same field shape on both sides. The `components`
field of type `component_tree` is the critical one.

---

## 1. Single page round-trip (smoke)

Start with one canvas_page. Establishes the basic mechanic
works before adding complexity.

### 1.1 Pick a content-rich page

**Action**: choose a page that exercises the typical Canvas
shape — multiple component instances, at least one entity
reference (media). For drupalcms 2.1, page 6 (Home) is the
richest with 24+ instances and media references.

```bash
ddev drush --root=docroot eval '
$p = \Drupal::entityTypeManager()->getStorage("canvas_page")->load(6);
echo "UUID: " . $p->uuid() . "\n";
echo "Title: " . $p->label() . "\n";
echo "Component instances: " . $p->get("components")->count() . "\n";
// Quick scan: distinct component_ids referenced.
$ids = [];
foreach ($p->get("components") as $item) {
  $ids[$item->get("component_id")->getValue()] = TRUE;
}
echo "Distinct components: " . count($ids) . "\n";
foreach (array_keys($ids) as $id) echo "  $id\n";
'
```

**Record**: the page UUID and component count.

### 1.2 Index closure (current-only for speed)

**Action**:

```bash
ddev drush --root=docroot cgi canvas_page 6 --closure --current-only
```

**Expected**: completes with a count of indexed entities — the
canvas_page itself + every media entity referenced from inputs.

**Watch for**: warnings about unresolvable target_ids — would
mean source's media library has dangling references. Pre-existing
bug not caused by content_graph; worth noting.

### 1.3 Export the package

**Action**:

```bash
ddev drush --root=docroot cgxp "canvas_page:PAGE_UUID" \
  --output=/tmp/canvas-smoke.zip
```

**Expected**: zip contains:

- `entities/canvas_page/PAGE_UUID.json`
- Several `entities/media/UUID.json` files
- Several `entities/file/UUID.json` files (per ADR 0001, asset
  bytes do NOT travel — only metadata)
- `entities/user/UUID.json` for the author

```bash
unzip -l /tmp/canvas-smoke.zip | head -30
```

**Critical check** — inspect the canvas_page payload to confirm
`inputs` JSON was rewritten:

```bash
unzip -p /tmp/canvas-smoke.zip entities/canvas_page/PAGE_UUID.json \
  | jq '.fields.components.values[] | select(.inputs | test("target_uuid"))' \
  | head -20
```

**Expected**: every `inputs` containing a reference now has
`{target_uuid: "...", target_entity_type: "media"}` instead of
`{target_id: "5"}`. **This is the load-bearing transformation
the Canvas provider does.** If you see raw `target_id` in the
exported payload, the rewriting failed.

**Record**: entity count breakdown from manifest:

```bash
unzip -p /tmp/canvas-smoke.zip manifest.json | jq '.counts'
```

### 1.4 Apply on the TARGET

**Action**:

```bash
ddev drush --root=docroot cgia /tmp/canvas-smoke.zip \
  --remote=https://target.ddev.site \
  --user=staging-bot --password='RemotePushSecret!' \
  --async --wait \
  --request-id="canvas-smoke-$(date +%s)"
```

**Expected**: 202 → polls → completed. All entities `created`
(target is fresh) including the canvas_page.

**Watch for**:

- Any `failed` on canvas_page → the rehydrator may be erroring;
  check target logs (`drush watchdog:show --filter=content_graph_canvas`)
- Reference resolution warnings in the report → some media UUIDs
  didn't resolve on target. Either (a) the source's media wasn't
  in the closure (operator-supplied root list was incomplete), or
  (b) target's media bytes weren't synced per ADR 0001

### 1.5 Verify the inputs got rewritten back to target_ids

**Action** on the TARGET:

```bash
ddev drush --root=docroot eval '
$matches = \Drupal::entityTypeManager()->getStorage("canvas_page")
  ->loadByProperties(["uuid" => "PAGE_UUID"]);
$page = reset($matches);
echo "Local id: " . $page->id() . "\n";
echo "Components: " . $page->get("components")->count() . "\n";
// Spot-check one inputs JSON for target_id translation.
foreach ($page->get("components") as $delta => $item) {
  $inputs = json_decode($item->get("inputs")->getValue(), TRUE);
  if (isset($inputs["media"]["target_id"])) {
    echo "delta $delta: media target_id = " . $inputs["media"]["target_id"] . " (local)\n";
    break;
  }
}
'
```

**Expected**: `media` (or whatever entity-reference prop) carries
a LOCAL `target_id` on the target, NOT a `target_uuid`. The
rehydrator translated the package's target_uuid → target's local
target_id.

**Critical**: if you see `target_uuid` still in the local data,
the rehydrator didn't fire. Most likely cause: the Component
config isn't on the target, so the schema reader returned empty.
Re-check §0.1 and re-apply.

### 1.6 Browse the page on target

**Action**: navigate to the page's URL on target.

**Expected**: page renders. Layout matches source. Media
appears (assuming asset bytes synced per §5).

**Watch for**:

- Empty component slots → component_id missing on target
  (re-check §0.1)
- Plain-text rendering of rich-text props → text_format missing
  (re-check §0.3)
- Broken images → asset bytes not synced (see §5)
- Generic fallback rendering → component_version mismatch
  between source's pinned hash and target's installed hash

**Record**: screenshot or note the rendered state.

---

## 2. Multi-page push

Realistic editorial workflow pushes several pages at once.

### 2.1 Push 4 pages together

**Action** — pick four pages of different shapes:

```bash
ddev drush --root=docroot eval '
foreach ([1, 2, 6, 7] as $id) {  // Careers, About us, Home, Page not found
  $p = \Drupal::entityTypeManager()->getStorage("canvas_page")->load($id);
  if ($p) echo $p->id() . " " . $p->uuid() . " " . $p->label() . "\n";
}
'

for id in 1 2 6 7; do
  ddev drush --root=docroot cgi canvas_page $id --closure --current-only
done

ddev drush --root=docroot cgxp \
  "canvas_page:UUID_CAREERS,canvas_page:UUID_ABOUT,canvas_page:UUID_HOME,canvas_page:UUID_404" \
  --output=/tmp/canvas-multi.zip

ddev drush --root=docroot cgia /tmp/canvas-multi.zip \
  --remote=https://target.ddev.site \
  --user=staging-bot --password='RemotePushSecret!' \
  --async --wait
```

**Expected**: all four pages land. Shared dependencies (media
used on multiple pages, the author user) appear as `skipped`
after their first occurrence.

**Watch for**: total `created` count higher than expected — could
mean shared media items are appearing once per page instead of
once total. The closure walker should dedupe them via the
visited set.

### 2.2 Spot-check rendering

Browse each of the four pages on target. Confirm they render
correctly. Note any visual diffs from source.

---

## 3. Edit-and-repush cycles (the core test)

The Canvas-specific revision lifecycle. Each edit type
exercises a different code path in the provider / rehydrator.

### 3.1 Edit a scalar input prop (no reference involved)

**Action** on source — change a heading text:

```bash
ddev drush --root=docroot eval '
$p = \Drupal::entityTypeManager()->getStorage("canvas_page")->load(6);
$tree = $p->get("components");
// Find the first sdc.haven_theme.heading instance and change its text.
foreach ($tree as $delta => $item) {
  if ($item->get("component_id")->getValue() === "sdc.haven_theme.heading") {
    $inputs = json_decode($item->get("inputs")->getValue(), TRUE);
    $inputs["heading_text"] = "EDITED: " . ($inputs["heading_text"] ?? "");
    $tree->get($delta)->set("inputs", json_encode($inputs));
    echo "Edited delta $delta\n";
    break;
  }
}
$p->save();
echo "New revision: " . $p->getRevisionId() . "\n";
'

ddev drush --root=docroot cgi canvas_page 6 --closure --current-only
ddev drush --root=docroot cgxp "canvas_page:PAGE_UUID" --output=/tmp/canvas-edit-1.zip
ddev drush --root=docroot cgia /tmp/canvas-edit-1.zip --remote=... --user=... --password=... --async --wait
```

**Expected counts**:

- `created` = 0
- `revised` = 1 (the canvas_page)
- `skipped` = everything else (media, author, etc.)
- `failed` = 0

**Watch for**:

- Any media items showing as `revised` — the canvas_page's edit
  shouldn't move their hashes. If they do, indicates an
  unexpected coupling between canvas_page hash + media hash.

### 3.2 Verify the edit landed on target

**Action** on target:

```bash
ddev drush --root=docroot eval '
$matches = \Drupal::entityTypeManager()->getStorage("canvas_page")
  ->loadByProperties(["uuid" => "PAGE_UUID"]);
$p = reset($matches);
foreach ($p->get("components") as $delta => $item) {
  if ($item->get("component_id")->getValue() === "sdc.haven_theme.heading") {
    $inputs = json_decode($item->get("inputs")->getValue(), TRUE);
    if (str_starts_with($inputs["heading_text"] ?? "", "EDITED:")) {
      echo "Edit reflected at delta $delta: " . $inputs["heading_text"] . "\n";
      exit;
    }
  }
}
echo "EDIT NOT FOUND\n";
'
```

**Expected**: the edited heading is on target. Browse the page to
confirm rendering reflects the new text.

### 3.3 Edit a reference prop — swap media on one component

**Action** on source — change the media a hero component points to:

```bash
ddev drush --root=docroot eval '
$p = \Drupal::entityTypeManager()->getStorage("canvas_page")->load(6);
$tree = $p->get("components");
foreach ($tree as $delta => $item) {
  if ($item->get("component_id")->getValue() === "sdc.haven_theme.hero-side-by-side") {
    $inputs = json_decode($item->get("inputs")->getValue(), TRUE);
    $oldId = $inputs["media"]["target_id"] ?? "?";
    // Pick a different media on this site.
    $other = \Drupal::entityTypeManager()->getStorage("media")
      ->getQuery()->accessCheck(FALSE)->range(0, 5)->execute();
    foreach ($other as $newId) {
      if ((string) $newId !== (string) $oldId) {
        $inputs["media"] = ["target_id" => (string) $newId];
        $tree->get($delta)->set("inputs", json_encode($inputs));
        echo "Swapped media from $oldId -> $newId at delta $delta\n";
        break 2;
      }
    }
  }
}
$p->save();
'

ddev drush --root=docroot cgi canvas_page 6 --closure --current-only
ddev drush --root=docroot cgxp "canvas_page:PAGE_UUID" --output=/tmp/canvas-edit-2.zip
ddev drush --root=docroot cgia /tmp/canvas-edit-2.zip --remote=... --user=... --password=... --async --wait
```

**Expected**:

- `revised` = 1 (the canvas_page; inputs JSON changed)
- `created` = 1 if the new media wasn't already on target,
  else `skipped`
- `failed` = 0

**Watch for**:

- The new media's `target_id` on target should be the LOCAL id
  on target, not the source's. Verify:

```bash
ddev drush --root=docroot eval '
$matches = \Drupal::entityTypeManager()->getStorage("canvas_page")
  ->loadByProperties(["uuid" => "PAGE_UUID"]);
$p = reset($matches);
foreach ($p->get("components") as $delta => $item) {
  if ($item->get("component_id")->getValue() === "sdc.haven_theme.hero-side-by-side") {
    $inputs = json_decode($item->get("inputs")->getValue(), TRUE);
    echo "delta $delta media: " . json_encode($inputs["media"]) . "\n";
  }
}
'
```

**Critical**: the value should be `{"target_id": "<local_id_on_target>"}` —
NOT `{"target_uuid": "..."}` and NOT the source's local id.

### 3.4 Add a NEW component referencing a NEW media

**Action** — this is the hardest case because it exercises both
the rehydrator + the closure walker finding a previously
unreferenced media:

1. Through Canvas's editor UI on source, add a new component
   instance (e.g. another hero) with a media reference to a
   media item that wasn't on any previously-pushed page.
2. Save.
3. Re-index, re-export, re-push.

```bash
ddev drush --root=docroot cgi canvas_page 6 --closure --current-only
ddev drush --root=docroot cgxp "canvas_page:PAGE_UUID" --output=/tmp/canvas-edit-3.zip
unzip -l /tmp/canvas-edit-3.zip | grep -c "entities/media/"
ddev drush --root=docroot cgia /tmp/canvas-edit-3.zip --remote=... --user=... --password=... --async --wait
```

**Expected**:

- The new media UUID appears in the package (the closure walker
  found it through the new component's inputs)
- `created` = 1 (the new media)
- `revised` = 1 (the canvas_page)
- `failed` = 0

**Watch for**: new media NOT in the zip → walker didn't find the
reference. The Component config for the new component might be
missing the entity_reference prop declaration, or the schema
reader misread it.

### 3.5 No-change re-push verifies idempotency

**Action** on source, no edits:

```bash
ddev drush --root=docroot cgxp "canvas_page:PAGE_UUID" --output=/tmp/canvas-replay.zip
ddev drush --root=docroot cgia /tmp/canvas-replay.zip --remote=... --user=... --password=... --async --wait
```

**Expected**:

- `created` = 0
- `revised` = 0
- `skipped` = total entity count
- `failed` = 0

**Watch for**: any non-skip outcome. The canvas_page's hash must
be stable across re-pushes with unchanged content. This is the
hardest test for the rewriting logic — if rewriting target_id
↔ target_uuid changes the hash even when content is the same,
re-pushes will look like revisions even when nothing changed.
This bug would erode trust in the pipeline.

---

## 4. Edge cases

### 4.1 Component versioning drift

This is the Canvas-specific edge case that the other submodules
don't have. Component instances pin to a `component_version`
xxh64 hash.

**Action**: on source only, modify a Component config (e.g.
edit `sdc.haven_theme.heading` to add a new prop). Save. The
hash bumps. Re-export an existing page that uses this
component.

```bash
unzip -p /tmp/canvas-edit-X.zip entities/canvas_page/PAGE_UUID.json \
  | jq '.fields.components.values[] | select(.component_id == "sdc.haven_theme.heading") | .component_version' \
  | sort -u
```

**Expected**: the version hash in the exported package matches
SOURCE's current hash for that component.

Now apply to target (which still has the OLD version):

```bash
ddev drush --root=docroot cgia /tmp/canvas-edit-X.zip --remote=... --async --wait
ddev drush --root=docroot eval '
$matches = \Drupal::entityTypeManager()->getStorage("canvas_page")
  ->loadByProperties(["uuid" => "PAGE_UUID"]);
$p = reset($matches);
foreach ($p->get("components") as $item) {
  if ($item->get("component_id")->getValue() === "sdc.haven_theme.heading") {
    echo "Pinned version: " . $item->get("component_version")->getValue() . "\n";
    break;
  }
}
'
```

**Expected**: target's canvas_page now has component_version =
SOURCE's hash, even though target's installed Component config
has a different hash. This is content_graph faithfully
preserving the source's pin.

**Whether Canvas's runtime handles this**: it's Canvas's
concern, not content_graph's. Different Canvas releases may
behave differently. Note in your validation findings.

**Cleanup**: sync the Component config to target via `drush cim`
before continuing other tests.

### 4.2 Page with a Drupal block plugin component

Some component_ids reference Drupal block plugins, e.g.
`block.views_block.blog-latest` on the Home page.

**Action**: confirm the page applies, then check the rendered
output.

**Expected**: page applies cleanly. Rendering depends on
whether the Views config (`views.view.blog`) is on target.

**Watch for**: a block.views_block.* component_id whose backing
view doesn't exist on target → the block instance applies but
renders nothing or an error. This is the config-discipline rule
again: Views are config, deploy via `drush cim`.

---

## 5. Asset transfer verification

### 5.1 Confirm media bytes exist on target

Per ADR 0001, package carries metadata only. Bytes synced
separately.

**Action**:

```bash
# On source — note one file's URI from a referenced media:
ddev drush --root=docroot eval '
$p = \Drupal::entityTypeManager()->getStorage("canvas_page")->load(6);
foreach ($p->get("components") as $item) {
  $inputs = json_decode($item->get("inputs")->getValue(), TRUE);
  if (isset($inputs["media"]["target_id"])) {
    $media = \Drupal::entityTypeManager()->getStorage("media")
      ->load($inputs["media"]["target_id"]);
    $source = $media->getSource();
    $fid = $source->getSourceFieldValue($media);
    $file = \Drupal\file\Entity\File::load($fid);
    echo "Source URI: " . $file->getFileUri() . "\n";
    break;
  }
}
'

# On target — confirm the file exists at the same URI:
ddev drush --root=docroot eval '
$path = \Drupal::service("file_system")->realpath("public://...path-from-source...");
echo "Exists on target: " . (file_exists($path) ? "yes" : "NO — sync media bytes") . "\n";
'
```

**Expected**: file exists on target. If not, sync media files
via rsync / S3 / your platform's media tool. content_graph
deliberately doesn't transfer bytes.

---

## 6. Cleanup

```bash
rm /tmp/canvas-*.zip
```

Revert source edits if desired.

---

## Done criteria

Canvas validation is complete when:

- §0: Component / Pattern / text_format / bundle config aligned
  between source and target
- §1.3: exported `inputs` JSON carries `target_uuid` (NOT
  `target_id`) — load-bearing rewrite confirmed
- §1.5: target's local data has `target_id` (NOT `target_uuid`)
  — load-bearing rewrite-back confirmed
- §1.6: page renders correctly on target
- §2.1: multi-page push lands all pages
- §3.1: scalar edit produces exactly 1 revised, target reflects
- §3.3: media swap produces 1 revised + 0 or 1 created for the
  new media; rehydrator translates new UUID to target's local id
- §3.4: new component with new media surfaces the new media as
  created on target
- §3.5: idempotent re-push is 100% skip_identical (the
  rewriting must be deterministic so hashes are stable)
- §4.1: component versioning drift: source's hash is preserved
  in target's canvas_page (rendering behavior is Canvas's
  concern)
- §5.1: out-of-band asset transfer per ADR 0001 followed

Most-critical failures to watch for:

1. **§1.3 / §1.5 rewriting failures** — `inputs` not getting
   target_id↔target_uuid translated. The pipeline appears to
   work but cross-site references break.
2. **§3.5 idempotency failure** — if re-pushes show revised
   instead of skipped, the rewriting is non-deterministic and
   operators will lose trust.
3. **§0 config drift not caught** — apply succeeds but
   components render broken because Component config isn't
   synced.

Capture findings into `docs/follow-ups.md` under §1 if anything
unexpected surfaces.
