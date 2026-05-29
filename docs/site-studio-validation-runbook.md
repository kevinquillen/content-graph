# Site Studio real-site validation runbook

End-to-end validation for `content_graph_site_studio` against
real Cohesion content. Goal: prove the cohesion_layout entity
+ its referenced media + the host node round-trip across two
Cohesion-enabled Drupal sites with rendering intact after
`drush cohesion:rebuild`.

**Approximate time**: 60–90 minutes after setup. Site Studio
validation is heavier than vanilla async because Cohesion's
rebuild step + visual verification add operator overhead.

## Prerequisites

Source environment: a Cohesion-enabled Drupal site with
content. The energize-ct-redesign project is the canonical
test bed; the runbook references its node IDs but any
Cohesion site works.

Target environment: a second Drupal site with:

- `content_graph` + `content_graph_remote` + `content_graph_site_studio`
- Cohesion + cohesion_elements + cohesion_templates installed
- The **same Cohesion config** as source (components, custom
  styles, templates) — synced via `cohesion_sync` or `drush
  cohesion:import` BEFORE this runbook runs
- The same Drupal content types as source (at minimum, the
  bundles for the host nodes you'll push)

The Cohesion config dependency is real. See the Site Studio
README's "Config dependency: deploy components FIRST" section
— if target's Cohesion config drifts from source's, the
content arrives but renders wrong. This runbook assumes the
deploy discipline is followed.

---

## 0. Pre-flight verification

Before touching content, confirm both sides agree on Cohesion
config.

### 0.1 Same component machine names on both sides

**Action**:

```bash
# On source:
ddev drush --root=docroot eval '
$components = \Drupal::entityTypeManager()->getStorage("cohesion_component")
  ->loadMultiple();
foreach ($components as $c) echo $c->id() . "\n";
' | sort > /tmp/source-components.txt

# On target (same command):
ddev drush --root=docroot eval '
... (same as above)
' | sort > /tmp/target-components.txt

diff /tmp/source-components.txt /tmp/target-components.txt
```

**Expected**: empty diff. Same component machine names on both
sides.

**Watch for**: any missing components on target. Run
`drush cohesion:import` on target before continuing.

### 0.2 Same custom styles

Same shape as 0.1 but for `cohesion_custom_style` entities.
Skip if you don't have any custom styles (lots of sites
don't).

### 0.3 Same content types / bundles

**Action**:

```bash
# Both sides:
ddev drush --root=docroot eval '
foreach (\Drupal\node\Entity\NodeType::loadMultiple() as $t) echo $t->id() . "\n";
' | sort
```

**Expected**: the bundles you'll push exist on both sides.

---

## 1. Single layout round-trip (smoke)

Start with one host node. Establishes the basic mechanic
works before adding complexity.

### 1.1 Pick a representative host

**Action**: choose a node that exercises the typical
Cohesion shape — a few components, at least one media
reference. For energize-ct-redesign, node 36 (Home Page)
or a typical landing page.

```bash
ddev drush --root=docroot eval '
$n = \Drupal\node\Entity\Node::load(NID_HERE);
echo "UUID: " . $n->uuid() . "\n";
echo "Bundle: " . $n->bundle() . "\n";
$layouts = $n->get("field_layout_canvas")->referencedEntities();
foreach ($layouts as $l) {
  echo "  layout uuid: " . $l->uuid() . "\n";
  echo "  json_values size: " . strlen($l->get("json_values")->value) . " bytes\n";
}
'
```

**Record**: the host UUID, the cohesion_layout UUID.

### 1.2 Index closure (current-only for speed)

**Action**:

```bash
ddev drush --root=docroot cgi node NID_HERE --closure --current-only
```

**Expected**: completes with a count of indexed entities. The
count includes the node + cohesion_layout + media + files
referenced from json_values.

**Watch for**: warnings about unresolvable references —
componentContent or media that no longer exists on source.

### 1.3 Export the package

**Action**:

```bash
ddev drush --root=docroot cgxp "node:HOST_UUID" \
  --output=/tmp/site-studio-smoke.zip
```

**Expected**: zip contains:

- `entities/node/HOST_UUID.json`
- `entities/cohesion_layout/LAYOUT_UUID.json`
- Several `entities/media/UUID.json` files
- Several `entities/file/UUID.json` files
- Possibly `entities/component_content/UUID.json` if the
  layout references content templates
- Possibly `entities/user/UUID.json` for the author

```bash
unzip -l /tmp/site-studio-smoke.zip | head -30
```

**Watch for**: missing entities/cohesion_layout/ — would
mean the provider didn't claim the layout. Stop and
investigate before continuing.

**Record**: entity count breakdown from manifest:

```bash
unzip -p /tmp/site-studio-smoke.zip manifest.json | jq '.counts'
```

### 1.4 Apply on the TARGET

**Action**:

```bash
ddev drush --root=docroot cgia /tmp/site-studio-smoke.zip \
  --remote=https://target.ddev.site \
  --user=staging-bot --password='RemotePushSecret!' \
  --async --wait \
  --request-id="ss-smoke-$(date +%s)"
```

**Expected**: 202 → polls → completed. All entities
`created` (target is fresh) including the cohesion_layout.

**Watch for**:

- Any `failed` on cohesion_layout entity → the provider's
  serialization or rehydrator has a bug
- Component references resolving as missing → the
  Cohesion config didn't sync correctly to target (re-check
  §0)

### 1.5 Run Cohesion rebuild on the TARGET

**Action**:

```bash
ddev drush --root=docroot cohesion:rebuild
ddev drush --root=docroot cr
```

**Expected**: rebuild completes without errors. Cohesion
regenerates styles + template fields from the new
json_values.

**Watch for**: rebuild errors mentioning component IDs not
found — the synced config doesn't include all components
the content references. Run `drush cohesion:import` and
retry.

### 1.6 Verify rendering on the TARGET

**Action**: load the page in a browser:
`https://target.ddev.site/node/LOCAL_NID`

**Expected**: page renders. Visual layout matches source
(at least in structure — minor styling differences acceptable
if theme/CSS differs).

**Watch for**:

- Empty fields where source had content → componentContent
  IDs not matched, or model field UUIDs differ (config drift)
- Missing images → media UUID mismatch or file bytes not synced
  (see ADR 0001 about out-of-band asset transfer)
- Broken layout / missing styles → cohesion:rebuild didn't
  run or hit errors

**Record**: screenshot the rendered page. Compare against the
source's rendering of the same node.

---

## 2. Multi-layout push

Site Studio sites typically have multiple pages updated
together. Push five at once.

### 2.1 Select five layouts

**Action**: pick 5 host nodes covering different patterns:

- Home page or other complex landing
- A simple content page
- A page with `component_content` references
- A page with many media references
- A typical content-heavy landing

For energize-ct-redesign:

```bash
ddev drush --root=docroot eval '
foreach ([36, 47, 58, 73, 84] as $nid) {  // replace with real NIDs
  $n = \Drupal\node\Entity\Node::load($nid);
  if ($n) echo $n->id() . " " . $n->bundle() . " " . $n->uuid() . " " . $n->label() . "\n";
}
'
```

**Record**: the five UUIDs.

### 2.2 Index, export, push

**Action**:

```bash
for nid in NID1 NID2 NID3 NID4 NID5; do
  ddev drush --root=docroot cgi node $nid --closure --current-only
done

ddev drush --root=docroot cgxp \
  "node:UUID1,node:UUID2,node:UUID3,node:UUID4,node:UUID5" \
  --output=/tmp/ss-multi.zip

ddev drush --root=docroot cgia /tmp/ss-multi.zip \
  --remote=https://target.ddev.site \
  --user=staging-bot --password='RemotePushSecret!' \
  --async --wait \
  --request-id="ss-multi-$(date +%s)"

# Then on target:
ddev drush --root=docroot cohesion:rebuild
ddev drush --root=docroot cr
```

**Expected**: all five hosts + their layouts + dependencies
land. `created` count high (first time the target sees these);
`revised` = 0; `failed` = 0.

**Watch for**: shared dependencies appearing as `created`
multiple times. Should appear once across the closure (e.g.
a hero image used on 3 of the 5 pages should resolve once).

**Record**: total counts, time elapsed.

### 2.3 Spot-check rendering on target

Browse each of the five pages on target. Confirm renderings
match source.

---

## 3. Edit-and-repush cycles (the core test)

This is what proves the cohesion_layout revision lifecycle
works end-to-end.

### 3.1 Edit a model field — change a hero title

**Action** on source — change a text field inside the
cohesion_layout's json_values. The simplest way is via the
Cohesion editor in the admin UI:

1. Open the host node in Cohesion editor on source
2. Find a text field (e.g., a Heading component's title)
3. Change the text
4. Save

OR via drush if you know the field UUID inside the model:

```bash
ddev drush --root=docroot eval '
$n = \Drupal\node\Entity\Node::load(NID1);
$layout = $n->get("field_layout_canvas")->referencedEntities()[0];
$json = $layout->get("json_values")->value;
// Modify the json_values directly — risky in production but fine for tests.
// Replace some specific text:
$modified = str_replace("Original Hero Title", "EDITED Hero Title via test", $json);
$layout->set("json_values", $modified);
$layout->save();
echo "Layout revision: " . $layout->getRevisionId() . "\n";
'
```

**Expected**: cohesion_layout entity has a new revision.

### 3.2 Re-index, re-export, re-push

**Action**:

```bash
ddev drush --root=docroot cgi node NID1 --closure --current-only
ddev drush --root=docroot cgxp "node:UUID1" \
  --output=/tmp/ss-edit-1.zip
ddev drush --root=docroot cgia /tmp/ss-edit-1.zip \
  --remote=https://target.ddev.site \
  --user=staging-bot --password='RemotePushSecret!' \
  --async --wait
ddev drush --root=docroot cohesion:rebuild
```

**Expected counts**:

- `created` = 0 (nothing new on target)
- `revised` = 1 (the cohesion_layout)
- `skipped` = everything else (node, media, etc. unchanged)
- `failed` = 0

**Watch for**:

- Host node showing `revised` → the node didn't actually change,
  so its hash shouldn't have moved. If it's revised, something
  is touching the node's hash that shouldn't (e.g., its
  field_layout_canvas item target_revision_id changed because
  the underlying layout got a new revision).
  
  Actually, this MIGHT be expected: ERR fields pin to a
  revision, and a new layout revision means the host's ERR
  item changes too. Worth noting if it happens.

**Record**: the revised counts. Expect either 1 (layout only)
or 2 (layout + host because of ERR pinning).

### 3.3 Verify rendered output reflects the edit

Browse the page on target. Confirm the hero title now shows
"EDITED Hero Title via test."

**Watch for**: page shows OLD title → cohesion:rebuild didn't
run, or rebuild didn't pick up the new revision. Run rebuild
manually and refresh.

### 3.4 Edit json_values to add a NEW component reference

**Action** on source: through the Cohesion editor, add a new
component instance to the canvas (e.g., add an Image
component referencing a NEW media item). Save.

**Expected on source**: the cohesion_layout has a new
revision. A new media UUID is now referenced inside
json_values.

### 3.5 Re-index, re-export, re-push, verify the new media

**Action**:

```bash
ddev drush --root=docroot cgi node NID1 --closure --current-only
ddev drush --root=docroot cgxp "node:UUID1" \
  --output=/tmp/ss-edit-2.zip
ddev drush --root=docroot cgia /tmp/ss-edit-2.zip \
  --remote=https://target.ddev.site \
  --user=staging-bot --password='RemotePushSecret!' \
  --async --wait
ddev drush --root=docroot cohesion:rebuild
```

**Expected**:

- `created` = 1 (the new media entity referenced from the new
  component)
- `revised` = 1+ (the cohesion_layout)
- `skipped` = the rest

**Watch for**: media entity NOT appearing in created → walker
didn't pick up the new reference. Check that json_values on
source actually has the new `[media-reference:media:UUID]` for
the new component.

**Record**: confirm the new media UUID landed on target by
inspecting the manifest or the file system.

### 3.6 No-change re-push verifies idempotency

**Action** on source, no edits:

```bash
ddev drush --root=docroot cgxp "node:UUID1" \
  --output=/tmp/ss-replay.zip
ddev drush --root=docroot cgia /tmp/ss-replay.zip \
  --remote=https://target.ddev.site \
  --user=staging-bot --password='RemotePushSecret!' \
  --async --wait
```

**Expected**:

- `created` = 0
- `revised` = 0
- `skipped` = total entity count
- `failed` = 0

**Watch for**: any non-skip outcome. cohesion_layout hash
must be stable across re-pushes with unchanged content.

---

## 4. Edge cases

### 4.1 Page with paired-key block reference

If energize-ct-redesign doesn't use Block reference / Node
reference components (it doesn't, per our earlier survey),
skip this section. If a different test site has one,
exercise the same edit cycle — change the referenced entity,
verify it surfaces in the closure walk.

### 4.2 Cohesion config drift detection

**Action**: rename a component on source (e.g., change
`cpt_ect_hero` to `cpt_ect_hero_v2`). Push a node that uses
the original component.

**Expected**: apply succeeds (content_graph doesn't know
about component machine names). Render breaks on target
(target's Cohesion config still has `cpt_ect_hero`).

**Record**: confirm content_graph apply DOES succeed (the
diagnostic for missing componentIds is on the roadmap — see
follow-ups.md). Operator's responsibility is to keep
cohesion_sync runs aligned with content pushes.

---

## 5. Asset transfer verification

### 5.1 Confirm media bytes exist on target

If you're using ADR 0001 out-of-band asset transfer (the
default), the package carries metadata only. Bytes must be
synced separately.

**Action**:

```bash
# On source, list one referenced file's URI:
ddev drush --root=docroot eval '
$layout = \Drupal\node\Entity\Node::load(NID1)
  ->get("field_layout_canvas")->referencedEntities()[0];
// Extract a media UUID from json_values, load it.
preg_match("/\[media-reference:media:([a-f0-9-]{36})\]/", $layout->get("json_values")->value, $m);
$media = reset(\Drupal::entityTypeManager()->getStorage("media")
  ->loadByProperties(["uuid" => $m[1]]));
$file = \Drupal\file\Entity\File::load($media->getSource()->getSourceFieldValue($media));
echo "Source URI: " . $file->getFileUri() . "\n";
echo "Realpath:   " . \Drupal::service("file_system")->realpath($file->getFileUri()) . "\n";
'

# On target, confirm the same URI resolves to a real file:
ddev drush --root=docroot eval '
$path = \Drupal::service("file_system")->realpath("public://path/from/source");
echo "Exists on target: " . (file_exists($path) ? "yes" : "NO — sync media bytes") . "\n";
'
```

**Expected**: file exists on target at the same URI.

**Watch for**: file missing on target → asset sync wasn't run.
This is operator responsibility per ADR 0001. Run rsync or
your platform's media sync tool, then verify rendering picks
up the images.

---

## 6. Cleanup

```bash
rm /tmp/ss-*.zip /tmp/site-studio-smoke.zip
```

Revert source edits if desired (typically not necessary —
edits are realistic content changes).

---

## Done criteria

Site Studio validation is complete when:

- §0: Cohesion config aligned between source and target
- §1: single host with cohesion_layout round-trips, renders
  cleanly after cohesion:rebuild
- §2.2: multi-host push lands all five hosts with their
  layouts intact
- §3.2: editing a model field produces exactly 1 (or 2 if ERR
  revision pinning fires) revised count, target reflects the
  edit after rebuild
- §3.5: adding a new component-with-media surfaces the new
  media as created on target, layout as revised
- §3.6: idempotent re-push is 100% skip_identical
- §5.1: asset bytes verified present on target (ADR 0001
  out-of-band sync followed)

Any failures here are real-world breakage points for
Cohesion sites running this pipeline. Capture into
`docs/follow-ups.md` under the Site Studio §2.2 diagnostic
gaps section.
