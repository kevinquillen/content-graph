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

## Component config caveat

Cohesion's component templates (`cohesion_component`,
`cohesion_template`, etc.) are **config entities**. They don't
transfer through content_graph (which handles content entities) —
manage them via Cohesion Sync or Drupal config export/import.

If a package references a component (`componentId: cpt_ect_hero`)
that doesn't exist on the target, Cohesion's rebuild will fail to
render that component placement. This isn't a content_graph bug —
it's the same "config must precede content" requirement that
applies to all Drupal config-dependent content (nodes need their
bundle, term entities need their vocabulary, etc.).

The structural preflight check on import surfaces missing config
where it can; the rehydrator-missing diagnostic we added in cgr
also catches some shapes. For Cohesion specifically, the operator
discipline is "deploy Cohesion config first, then push content."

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
