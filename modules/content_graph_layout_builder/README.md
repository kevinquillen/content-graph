# Content Graph: Layout Builder

Indexes inline blocks and `block_content` references inside
`layout_section` fields, and rehydrates those layouts on import.

Enable on any site whose content uses Layout Builder. Without this
submodule, the closure walker silently skips over `layout_section`
fields — nodes still index, but the inline blocks they own are
invisible to the graph and won't ship in promotion packages.

## What it does

### Export side — `LayoutBuilderProvider`

A `#[ContentGraphProvider(priority: 10)]` plugin that handles
**any** entity with a `layout_section` field (not just nodes). For
each section component it discovers:

| Component plugin family             | Edge emitted                                          |
|-------------------------------------|-------------------------------------------------------|
| `inline_block:{bundle}`             | `layout_inline_block` → `block_content` by UUID       |
| `block_content:{uuid}`              | `layout_reusable_block` → `block_content` by UUID     |
| `field_block`, `views_block`, ...   | (none — config-owned, no entity dependency to track)  |

The edges feed straight into the closure walker, so an inline block's
own field references (a media reference inside the block's body, a
taxonomy term in a tagging field, etc.) get followed recursively the
same way any other entity's references do.

When the package builder serializes a host entity, `serializeForPackage()`
walks every `Section` value object through its public API and emits a
portable JSON structure (`layout_id`, `layout_settings`, `components`
with `plugin_id`, `region`, `weight`, and `configuration`). Inline-block
component configurations get the `block_uuid` interpolated next to the
host-local `block_id` so the target site can re-resolve the reference
after the block_content entity itself lands.

### Import side — `LayoutSectionRehydrator`

A `FieldRehydratorInterface` implementation tagged with
`content_graph.field_rehydrator`. The `EntityApplier` consults the
registry whenever it sees a `layout_section` field on an incoming
payload and gets back native `Section` + `SectionComponent` value
objects in the shape Drupal's field setter expects.

Per-component handling:

| Plugin family               | Behavior                                              |
|-----------------------------|-------------------------------------------------------|
| `inline_block:{bundle}`     | `EntityMatcher` resolves `block_uuid` → local block, sets `block_id` + `block_revision_id`, drops the portable `block_uuid` key from the runtime config |
| `block_content:{uuid}`      | Passthrough — Drupal core resolves the UUID at render time |
| `field_block` / `views_block` / `system_branding_block` | Passthrough |
| Unknown plugin id           | Component dropped with a warning rather than landing a layout that errors at render |

When an inline block can't be resolved on the target (the matching
block_content entity hasn't applied yet, or was excluded from the
package), the component is dropped with a warning and the rest of
the section still applies. The applier's transaction wrapper means
no half-applied section ever persists.

## Round-trip guarantees

Tested end-to-end in `tests/src/Kernel/Rehydrator/LayoutBuilderRoundTripTest`:

- A node with a single inline-block section round-trips: same
  layout id, same component uuid, same region, same plugin id,
  block_content entity recreated locally.
- Multi-section, multi-inline-block layouts preserve section order,
  layout settings, component weights, and per-component regions.
- Re-applying the same package against an unchanged target is a
  no-op (every entity resolves to `skip_identical`).
- Applying a divergent layout against an existing node cuts exactly
  one new revision; the prior revision keeps its old layout intact
  and the new revision becomes the default with the packaged
  layout's content.

## Adding support for a new field type

The `LayoutSectionRehydrator` is the reference implementation of
the `FieldRehydratorInterface` extension point introduced by this
submodule's work. To add support for a new field type that needs
non-trivial reconstruction (paragraphs, canvas, block_field, etc.):

1. Implement `FieldRehydratorInterface` in your provider submodule.
2. Tag the service with `content_graph.field_rehydrator`.
3. Return `['values' => ..., 'warnings' => ...]` from `rehydrate()`.

```yaml
content_graph_paragraphs.rehydrator.entity_reference_revisions:
  class: Drupal\content_graph_paragraphs\Rehydrator\ParagraphRehydrator
  arguments:
    - '@content_graph.import.entity_matcher'
  tags:
    - { name: content_graph.field_rehydrator }
```

The registry resolves field type → rehydrator at apply time. First
match wins; multiple rehydrators for the same field type are not
supported (use priorities on the provider plugin instead if you
need ordered resolution).

## Out of scope

- **Per-component revision pinning.** Inline blocks in Drupal core
  store specific revision ids in the component config. On import
  the rehydrator pins to the **latest** revision of the resolved
  block, because revision ids don't transfer between sites.
- **`block_serialized` content.** Layout Builder can serialize an
  unsaved block draft directly into the component config. The
  exporter strips this key — the block_content entity ships
  separately and the import log tracks it by hash.
- **Custom block plugin types** outside the families listed in the
  matrix above are passed through unchanged with a warning. If a
  target site recognizes the plugin id, the layout renders; if not,
  the affected component renders as an error region (Drupal core
  default behavior).

## Tests

```bash
ddev exec ./vendor/bin/phpunit -c docroot/core/phpunit.xml.dist \
  docroot/modules/custom/content_graph/modules/content_graph_layout_builder/tests
```

Coverage:

- **Unit** — `LayoutSectionRehydratorTest`: `supportsFieldType`,
  inline-block `block_uuid` stripping, plugin-family passthrough,
  missing-block warning emission.
- **Kernel** — `LayoutSectionRehydratorKernelTest`: real storage
  resolves inline-block UUIDs to local ids; rehydrated values
  survive save and reload; symmetric round trip through the
  provider's serializer.
- **Round-trip** — `LayoutBuilderRoundTripTest`: full
  export → wipe → import → assert layout for single-section,
  multi-section, idempotent reapply, and divergent-target
  (new-revision) cases.
