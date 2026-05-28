# Content Graph: Site Studio

Adds Acquia Site Studio (Cohesion) support to the `content_graph`
projection. Lets a `cohesion_layout` entity — and the host that
references it via `cohesion_entity_reference_revisions` — round-trip
through promotion packages just like any other content.

Enable on any site whose pages use Cohesion's layout canvas. Without
this submodule, the closure walker silently skips
`cohesion_entity_reference_revisions` fields and packages ship missing
the referenced layout content entirely.

## How it fits together

Site Studio's storage model:

- Host entity (typically a node) carries `field_layout_canvas` of
  type `cohesion_entity_reference_revisions` — same shape as
  Paragraphs ERR, just a Cohesion-specific field type.
- That field references one `cohesion_layout` entity per host
  (always one, not many).
- The `cohesion_layout` entity holds the structured content in a
  large JSON blob (`json_values`), plus derived render artifacts
  (`styles`, `template`, `last_entity_update`).
- Inside `json_values`, references to media and files are encoded
  inline as `[media-reference:media:UUID]` and
  `[media-reference:file:UUID]` tokens.

## What this submodule does

### Provider — `CohesionLayoutProvider`

Plugin at `priority: 40` (same as Paragraphs) that claims
`cohesion_layout` entities. Three behaviors:

1. **Edge discovery via the default provider** for any standard
   entity_reference / file / image / link / ERR fields on the
   layout itself.
2. **Blob-walking** via `CohesionJsonReferenceWalker`: scans
   `json_values` for `[scheme:type:uuid]` patterns and emits edges
   for each, so the closure walker pulls referenced media + files
   into the export.
3. **Package serialization** strips four fields:
   - `parent_id` — host's local ID, meaningless on the target
     (rebound by ERR's `postSave()` on save)
   - `styles`, `template` — derived from `json_values` by
     Cohesion's rebuild step
   - `last_entity_update` — Cohesion's internal change-tracking
     timestamp

### Rehydrator — `CohesionEntityReferenceRevisionsRehydrator`

Implements `FieldRehydratorInterface` for the
`cohesion_entity_reference_revisions` field type. Translates
packaged items (`{target_uuid, target_entity_type}`) back to runtime
shape (`{target_id, target_revision_id}`) by looking up the local
entity via the matcher.

Same logic as the Paragraphs ERR rehydrator, intentionally
duplicated rather than cross-imported so this submodule installs
independently on Cohesion-only sites.

## Round-trip guarantees

For Drupal → Drupal promotion (the primary use case):

- `json_values` transfers **verbatim**. Cohesion's reference tokens
  use UUIDs, which content_graph already preserves cross-site.
- Referenced media + files are pulled into the closure by the blob
  walker; they round-trip alongside the layout.
- Parent pointers (`parent_type`, `parent_id`, `parent_field_name`)
  rebind correctly when the host saves its
  cohesion_entity_reference_revisions field — same mechanism that
  works for Paragraphs.
- Revisions work the standard way: a layout edit on the source
  becomes a new `cohesion_layout` revision; on import, the planner
  classifies it as `create_revision` and cuts a new revision on the
  target.

## Mandatory post-import step

**Run `drush cohesion:rebuild` after applying a package.** The
applier writes new `json_values` but does not regenerate `styles`
or `template` — Cohesion needs to do that from the blob. Without
the rebuild, the target's pages render with stale CSS and Twig
until rebuild fires.

Typical deploy workflow on the target:

```bash
drush cgia /tmp/promotion.zip
drush cohesion:rebuild
drush cr
```

Editor / async pipeline variant: include `cohesion:rebuild` in the
post-import hook on the target side, or wire it into the queue
worker's post-consume step. (For now, document and let the
operator handle it; auto-triggering rebuild from within
content_graph creates a hard runtime dependency on Cohesion that we
don't otherwise need.)

## Config dependency: deploy components FIRST

Site Studio splits its model across content and config. content_graph
only handles the content side; Cohesion's config (components,
custom styles, templates, base styles, website settings) is
**not in the package** and must be deployed separately.

### What's content vs. config

| Item | Travels via |
|---|---|
| `cohesion_layout` entity (the json_values blob) | content_graph |
| Media + files referenced from the blob | content_graph |
| Host node carrying `field_layout_canvas` | content_graph |
| `cohesion_component` (e.g. cpt_ect_hero) | **cohesion_sync** |
| `cohesion_custom_style` | **cohesion_sync** |
| `cohesion_template` | **cohesion_sync** |
| `cohesion_base_styles`, `cohesion_website_settings` | **cohesion_sync** |

### Correct deploy sequence on the target

```bash
drush cim                          # Drupal config (incl. bundles)
drush cohesion:import              # cohesion_sync — components, styles, templates
drush cgia /tmp/package.zip        # content_graph applies content
drush cohesion:rebuild             # regenerate styles + template from json_values
drush cr                           # clear caches
```

Steps 1–2 happen at deploy time (CI/CD), BEFORE any content push.
Steps 3–5 happen per content push. If step 2 is skipped or run
against a stale Cohesion config, content pushes silently render
empty or broken because they reference componentIds and style
machine-names that aren't present on the target.

### Why UUIDs line up (and where they don't)

The json_values blob has three different identifier shapes, each
with its own stability story:

1. **`componentId: "cpt_ect_hero"`** — component machine name.
   Stable as long as cohesion_sync deployed the same component
   to the target.
2. **Field UUIDs inside the model** (e.g.
   `4c96f426-bf12-4257-b4a4-b78a5c47964f`) — internal to the
   component's definition. cohesion_sync preserves them
   across sites.
3. **`[media-reference:media:UUID]`** — content entity UUID.
   content_graph preserves it via the closure walker.

All three line up **if the deploy discipline is followed**.
They break in specific situations:

- **Component re-created on target instead of synced from
  source.** The component has the same machine name but
  different internal field UUIDs. Content from source
  references the source's UUIDs and silently fails to bind
  values. Avoid by never creating components directly on the
  target — treat target's Site Studio config as read-only.
- **Component renamed on source, sync not run on target.**
  Content references a componentId that doesn't exist. Cohesion
  logs warnings and renders nothing in that placement. Avoid by
  running cohesion:import before any content push that touches
  the renamed component.
- **Custom style referenced but not synced.** Same shape as
  component-missing; same fix.

### Diagnostic gap

content_graph's structural preflight today catches missing
content (missing media, missing referenced node). It does NOT
currently parse json_values for `componentId` values and verify
each one exists in the target's cohesion_component config — that
diagnostic is on the roadmap (see docs/follow-ups.md).

## What's NOT in this submodule

Per design decision (see chat-log + docs/follow-ups.md):

- **Component inventory sidecar.** Not built. The raw `json_values`
  is the source of truth. Future migration tooling (a transformer
  to Drupal Canvas, Optimizely, or any non-Cohesion target) will
  produce its own intermediate format from the raw blob — pushing
  that logic up to this submodule is YAGNI.
- **Cohesion config sync.** Out of scope. Cohesion has its own
  `cohesion_sync` module for component template + custom style
  config transfer. content_graph handles content; configuration is
  Cohesion's existing tooling.
- **Auto-trigger `drush cohesion:rebuild`.** Documented as an
  operator step. Auto-triggering would add a hard runtime dep on
  the Cohesion API; we'd rather stay loose-coupled.

## Tests

```bash
ddev exec ./vendor/bin/phpunit -c docroot/core/phpunit.xml.dist \
  docroot/modules/custom/content_graph/modules/content_graph_site_studio/tests
```

Coverage:

- **Unit — `CohesionJsonReferenceWalkerTest`**: 7 cases / 16
  assertions covering canonical references, dual-scheme extraction,
  dedup, compact-UUID normalization, malformed input, false-positive
  resistance, realistic multi-component blob walk.
- **Unit — `CohesionEntityReferenceRevisionsRehydratorTest`**: 4
  cases / 12 assertions covering field-type matching, single-item
  resolution with revision id, missing target_uuid handling,
  unresolvable target handling.

Kernel + real-site validation against a Cohesion install is the
next step; documented in `docs/follow-ups.md`.
