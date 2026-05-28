# Content Graph: Paragraphs

Adds Paragraphs support to the `content_graph` projection. Discovers
paragraph references as graph edges, packages paragraph entities for
export, and rehydrates them on import — including arbitrarily nested
trees.

Enable on any site whose content uses
[drupal/paragraphs](https://www.drupal.org/project/paragraphs).
Without this submodule, the closure walker silently skips
`entity_reference_revisions` fields and packages ship missing the
referenced paragraph entities; the importer can't reconstruct the
paragraph tree.

## What it does

### Export side — `ParagraphProvider`

A `#[ContentGraphProvider(priority: 40)]` plugin that handles
`paragraph` entities specifically. Edge discovery delegates to
`DefaultEntityProvider`, so any reference field on a paragraph
contributes outgoing edges to the graph:

- `entity_reference_revisions` → nested paragraphs (the recursive
  case the closure walk handles naturally)
- `entity_reference` → media, taxonomy, other entities the
  paragraph references
- `file` / `image` → asset bytes
- `link` (entity URIs) → linked entities

Package serialization strips the paragraph's `parent_id` column
because the host's local id doesn't transfer between sites.
`parent_type` and `parent_field_name` stay; they're stable across
sites. Parent re-binding on import is handled by
`entity_reference_revisions`' own `postSave()` (see below).

### Import side — `EntityReferenceRevisionsRehydrator`

A `FieldRehydratorInterface` implementation tagged
`content_graph.field_rehydrator`. The `EntityApplier` consults the
`FieldRehydratorRegistry` whenever it sees an
`entity_reference_revisions` field on an incoming payload and gets
back the runtime field shape Drupal expects.

Per-item handling:

| Packaged shape | Rehydrated shape |
|---|---|
| `{target_uuid: 'abc', target_entity_type: 'paragraph'}` | `{target_id: <local_id>, target_revision_id: <latest_local_revision_id>}` |
| `target_uuid` missing | item dropped, warning emitted |
| `target_uuid` not resolvable on target | item dropped, warning emitted |
| target entity type doesn't support revisions | `{target_id: <local_id>}` (no revision_id) |

**Parent pointer surgery is automatic** — this rehydrator does NOT
touch the paragraph's `parent_type`/`parent_id`/`parent_field_name`
columns. The `entity_reference_revisions` field's own
`postSave()` (in `EntityReferenceRevisionsItem`) sets parent
pointers on each referenced paragraph when the host saves the
field with the rewritten target_id. Leverages the contrib module's
built-in behavior; we don't reinvent it.

## Round-trip guarantees

Tested end-to-end in
`tests/src/Kernel/Rehydrator/ParagraphRoundTripTest`:

- **Single-level paragraphs round-trip**: host node → field_paragraphs
  → text_block paragraph → field_body. Export, wipe, import. Local
  IDs differ, UUIDs match, parent pointers rebind to the new local
  host id.
- **Nested paragraphs round-trip**: host node → outer container
  paragraph → field_inner_paragraphs → inner text_block paragraph.
  Both levels rebind their parent pointers correctly during the
  topological apply order (inner before outer before host).
- **Idempotent re-apply**: re-applying the same package against an
  unchanged target is a no-op (every entity resolves to
  `skip_identical`).

## Topological apply order

The import applier processes entities in dependency-topological
order using the closure's edge list. For a deeply-nested paragraph
tree `node → para_A → para_B → para_C`:

1. `para_C` applies first (no outgoing paragraph deps of its own)
2. `para_B` applies (its ERR field resolves because `para_C` is on
   the target)
3. `para_A` applies (its ERR field resolves to local `para_B`)
4. `node` applies last (its ERR field resolves to local `para_A`)

Each save fires
`EntityReferenceRevisionsItem::postSave()` which sets `parent_type`
/ `parent_id` / `parent_field_name` on the just-saved children.
Parent pointers rebind at each level automatically — no manual
parent-pointer surgery in this submodule's code.

## What's NOT handled here

- **Custom field types within paragraphs** (e.g., a "Paragraphs
  Library" reference, conditional fields plugin output, geolocation
  fields with unusual normalization). The default field walker
  handles standard reference types. Exotic field types may need
  their own `FieldRehydratorInterface` implementation — same
  pattern this submodule uses for ERR.
- **Per-translation ERR handling.** The rehydrator uses the default
  language of each ERR target. Multilingual paragraph trees may
  need additional verification on real-world data; Drupal core's
  ERR field handles translations via its own normalization so the
  common case should work, but unusual translation setups warrant
  a spot-check.
- **Inline blocks containing paragraphs.** If you have
  `block_content` entities (Layout Builder inline blocks) that
  themselves carry `field_paragraphs`, you need BOTH this
  submodule AND `content_graph_layout_builder` enabled. They run
  independently — the LB provider contributes the inline-block
  edges; this provider walks the paragraph subtree.
- **Cycles in unusual setups.** A → B → A (paragraph A references
  B which references back to A) is theoretically possible via
  custom fields. The walker detects cycles via the visited set
  and reports them as warnings; the applier still saves the
  cyclic entities but the parent_pointer for the cycle's "last"
  link will be last-write-wins.

## Adding support for similar field types

The `EntityReferenceRevisionsRehydrator` is the reference
implementation for the `entity_reference_revisions` field type.
To handle another rev-aware reference field type (e.g., a
custom field that wraps ERR), follow this submodule's pattern:

1. Implement `FieldRehydratorInterface` in your provider submodule.
2. `supportsFieldType('your_field_type')` returns TRUE.
3. `rehydrate($fieldName, $packagedValues)` translates each item's
   `target_uuid` → local `target_id` via `EntityMatcher`, looks up
   the latest local revision_id, returns
   `['values' => [...], 'warnings' => [...]]`.
4. Tag the service with `content_graph.field_rehydrator`.

## Single-parent invariant

Paragraphs are designed to be single-parent: every paragraph entity
belongs to exactly one host via `parent_type` / `parent_id` /
`parent_field_name`. This isn't an arbitrary constraint — it's the
editorial-safety guarantee that makes paragraphs usable. If a single
paragraph could be referenced from many hosts, editing it on one
page would silently change content on every other page using it,
across editors who have no way to see that dependency.

Our implementation relies on this invariant:

- The closure walker visits each paragraph entity exactly once via
  its visited set.
- `EntityReferenceRevisionsItem::postSave()` rebinds the paragraph's
  parent pointers on each save — works because there's exactly one
  parent to bind to.
- The first-touch / skip_identical dedup logic correctly does NOT
  kick in for paragraphs across different host packages, because
  each host owns its own paragraph subtree.

If a future submodule wants to support shared paragraphs (the
`paragraphs_library` contrib pattern), it MUST do so through an
explicit wrapper-entity pattern (a library_item entity that owns
the paragraph, with hosts referencing the wrapper). Do not attempt
to make the base paragraph entity multi-parent — it violates the
storage model and the editorial UX both.

## Out of scope (v2+)

- **Per-revision pinning of nested paragraphs.** The rehydrator
  pins to the latest local revision of each ERR target. Revision
  IDs don't transfer between sites, and matching by content_hash
  to pick "the equivalent revision" is V2 territory.
- **`paragraphs_library` references.** The library module stores
  paragraphs in a reusable library; ERR fields reference library
  items by id+revision. Currently these round-trip via the same
  ERR path. If the library entity itself needs custom treatment,
  add a dedicated provider for it.
- **Per-paragraph behavior plugin migration.** The Paragraphs
  module's behavior plugins persist config in `behavior_settings`.
  Plugin IDs are config-owned; if the target site has different
  behavior plugins installed, the round-trip is silently broken.
  Same caveat applies to LB component plugins and is a
  governance concern, not something the module can enforce.

## Tests

```bash
ddev exec ./vendor/bin/phpunit -c docroot/core/phpunit.xml.dist \
  docroot/modules/custom/content_graph/modules/content_graph_paragraphs/tests
```

Coverage:

- **Unit** — `EntityReferenceRevisionsRehydratorTest`: field-type
  matching, single-item resolution with revision id, multi-item
  ordering, missing target_uuid handling, unresolvable target
  handling, non-revisionable target handling, partial-result mixed
  case.
- **Kernel** — `ParagraphRoundTripTest`: single-level paragraph
  round-trip (export → wipe → import → verify parent pointers
  rebound), nested paragraph round-trip (two-level tree, topological
  apply order, both levels' parent pointers correct), idempotent
  re-apply.
