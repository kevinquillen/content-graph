# Content Graph: Drupal Canvas

Adds Drupal Canvas support to the `content_graph` projection. Lets
`canvas_page` entities (and the media + content they reference)
round-trip through promotion packages.

Enable on any site whose page-building uses Canvas. Without this
submodule, the closure walker won't discover entity references
embedded inside component `inputs` JSON — packages would ship pages
with media references that don't resolve on the target.

## How Canvas's storage looks

Canvas is structurally cleaner than other page builders:

| Item | Where |
|---|---|
| `canvas_page` | Content entity (own table + revisions + translations) |
| `components` field | Multi-value `component_tree` field on canvas_page |
| Each component instance | One field item with explicit columns |
| Tree structure | `parent_uuid` + `slot` columns per item (normalized) |
| Component template ID | `component_id` column (machine name → Component config) |
| Version pinning | `component_version` (xxh64 hash of the Component config version) |
| Instance content | `inputs` (JSON column) — runtime prop values |

Inside `inputs`, Drupal's standard entity_reference field shape
stores references with LOCAL ids:

```json
{
  "media": {"target_id": "5"},
  "heading_text": "Hello world"
}
```

The Component config (e.g. `sdc.haven_theme.hero-side-by-side`)
declares each prop's `field_type` and `field_storage_settings`.
This submodule reads those declarations to know which input prop
names are entity references and to which entity type.

## What this submodule does

### Provider — `CanvasPageProvider`

Claims `canvas_page` entities. Two responsibilities beyond the
default provider's behavior:

1. **Walks each component_tree item's `inputs` JSON** via
   `CanvasComponentSchemaReader`. For every prop declared as
   `entity_reference` (or `entity_reference_revisions` / `file` /
   `image`), extracts the local target_id, resolves to a UUID,
   and emits an edge so the closure walker pulls the referenced
   entity into the export.

2. **Rewrites `inputs` JSON during serialization** so the package
   carries `{target_uuid: "..."}` instead of `{target_id: "..."}`.
   The rehydrator on the import side translates back to a new
   local target_id.

### Rehydrator — `ComponentTreeFieldRehydrator`

Implements `FieldRehydratorInterface` for the `component_tree`
field type. On apply, walks each item's `inputs` JSON and
resolves each `target_uuid` back to a local `target_id` via the
EntityMatcher.

### Schema reader — `CanvasComponentSchemaReader`

Reads a Component config entity's `versioned_properties.active.
settings.prop_field_definitions` and returns the per-prop
schema. Cached per-component-id within a process so a page with
many instances of one component only loads the Component config
once.

## Config dependency: deploy components FIRST

Same governance rule as Site Studio. Canvas splits its model
across content and config; content_graph handles content; Canvas
config (Component, JavaScriptComponent, Pattern, BrandKit,
AssetLibrary, ContentTemplate, etc.) is deployed via Drupal's
standard config sync.

### Correct deploy sequence on the target

```bash
drush cim                 # Drupal config — incl. Canvas Component definitions
drush cgia /tmp/pkg.zip   # content_graph applies content
drush cr                  # clear caches
```

If a Component referenced by content isn't deployed on the target,
the schema reader returns an empty prop map, the rehydrator can't
know which inputs are references, and the affected component's
inputs apply unchanged (still in `target_uuid` shape). The component
renders incorrectly until the operator deploys the Component config
and re-applies.

### Component versioning

Canvas stores a `component_version` (xxh64 hash) per instance,
pinning which version of the Component config the instance was
authored against. If source's component v1 differs from target's
v2, the source's instances reference v1's hash but target only has
v2 installed.

This submodule **preserves the source's component_version verbatim
in the package**. Whether the target's Canvas runtime gracefully
handles a missing hash is Canvas's concern, not content_graph's.
The recommended discipline: keep Component config versions aligned
across environments via config sync.

## Cross-site reference fidelity

Canvas's native `target_id` storage is fundamentally cross-site
hostile — it's local on the source, meaningless on the target.
This submodule's UUID rewriting on export + target_id resolution
on import is what makes round-trip possible.

The same caveat as Site Studio applies: any reference whose
target entity isn't in the package's closure (because it's
config, or because the user excluded it from the export) will
fail to bind on the target. content_graph can only ship what
it's told to ship. Operators must include all referenced
content in their exports — same discipline as any Drupal
deployment.

## Tests

```bash
ddev exec ./vendor/bin/phpunit -c docroot/core/phpunit.xml.dist \
  docroot/modules/custom/content_graph/modules/content_graph_canvas/tests
```

Coverage:

- **Unit — `ComponentTreeFieldRehydratorTest`**: field-type
  matching, single-reference rehydration, multi-value reference,
  missing Component config (pass-through), unresolvable UUID
  (drop + warning), non-reference props untouched, malformed
  inputs JSON graceful degradation, empty-inputs items (sections,
  spacers) handled cleanly.

Kernel test + real-site validation against a Canvas install is
the next step; documented in `docs/follow-ups.md`.

## Known gaps / future work

See `docs/follow-ups.md` for the full list. Highlights:

- **Block components** (`block.views_block.*`, `block.system_main_block`,
  etc.): canvas can wrap Drupal block plugins as components. The
  view / block plugin IDs are config and deploy via `cim`, not
  content_graph. If a Views block references content (e.g. a
  view that filters by node bundle), the referenced content is
  found via the view, not via the component tree — content_graph
  doesn't currently chase those indirect references.
- **Component versioning drift**: when source and target have
  different Component config versions, content_graph preserves
  the source's hash but doesn't validate against the target's
  installed versions. A future preflight could verify each
  instance's component_version is present on the target.
- **Text format references in `text_long` props**: the `format`
  key in rich text values (e.g. `canvas_html_block`) is a
  text_format config reference. content_graph doesn't surface
  this as an edge; missing text formats on the target would
  fall back to plain text rendering.
- **Inline media embeds in rich text**: HTML embeds like
  `<drupal-media data-entity-uuid="...">` inside `text_long` props
  are not yet walked. Walker enhancement is straightforward when
  a customer site exercises this pattern.
