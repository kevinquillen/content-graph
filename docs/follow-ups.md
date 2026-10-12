# Follow-ups and Roadmap

Snapshot of what's parked, in three tiers:

1. **Open commitments** — ADR 0002 items that were promised but not
   yet implemented in code. These are the highest priority because
   the security ADR claims a guarantee that the code doesn't yet
   fully enforce.
2. **Major next pieces** — discrete features that build on what's
   shipped. Each is roughly a branch-sized effort.
3. **Background roadmap** — submodules, alternative backends,
   adjacent tools.

Last updated 2026-07-27. Section 6 hygiene items closed out. All
DONE markers below were audited against the code on this date and
confirmed accurate. The canvas migration and scaffold submodules
were split out of this repo (see section 2.5).

---

## 1. ADR 0002 commitments ✓ DONE

Audited 2026-06-01. All three items shipped — this section was
stale.

### 1.1 Zip-bomb mitigations ✓ DONE

`PackageValidator` checks file count and compression ratio from the
central directory, then measures `maxTotalBytes` and `maxEntryBytes`
while streaming each entry for its checksum. Defaults match the ADR:
2 GB / 2 GB / 50,000 / 1000:1. Operator-overridable through
`content_graph.async` config keys `package_max_file_count` and
`package_max_compression_ratio`. Covered by
`testZipBombHighCompressionRatioIsRejected` and
`testZipBombHighFileCountIsRejected` in PackageValidatorTest.

Those checks run after `ZipPackageReader::open()` has already decoded
the control files, and the validator's own entity pass decodes every
entity payload, so the reader caps both: by declared size from the
central directory before inflating, and by a counted read that stops one
byte past the cap in case the declaration understates the entry: 128 MiB per control file and 32 MiB per entity
payload by default (`package_max_control_file_bytes`,
`package_max_entity_file_bytes`). Covered by ZipPackageReaderLimitsTest
and `testOversizedEntityPayloadIsReportedAsAnError`.

### 1.2 Path traversal canonicalization ✓ DONE

Three layers of defense in `PackageValidator`:

- Entry-name traversal (`testPathTraversalEntryIsRejected` — rejects
  `entities/../escape.json` shapes).
- Entity-payload URI traversal (`testEntityPayloadWithTraversalUriIsRejected`
  — rejects `private://../../etc/passwd` in file uri fields).
- Unsafe URI scheme rejection (`testEntityPayloadWithUnsafeSchemeIsRejected`
  — rejects `php://filter/...` and similar).

All three surface as `unsafe entry name` / `unsafe URI` errors and
fail validation before the planner sees the payload.

### 1.3 Sensitive-field redactor checklist ✓ DONE

`SensitiveFieldRedactor::fromConfig()` reads the denylist from
`content_graph.redactor:field_names` (config-sync friendly).
Default is `[pass]`; the class docblock and content_graph_staging
README document the extension pattern and call out the field
types operators most commonly need to add (API tokens, OAuth
refresh tokens, encrypted-field ciphertext).

---

## 2. Major next pieces

### 2.1 "Send to Staging" editor bulk action ✓ DONE

Shipped on `feat/stage-push` as the `content_graph_staging`
submodule. Foundations + four follow-ups (per-node operation,
Drush command, status proxy, retry) all landed:

- `StagingDestination` config entity + admin CRUD with Key module
  credential storage.
- `StagingDispatcher` service wrapping ContentPackageBuilder +
  AsyncRemoteImportClient.
- `content_graph_staging_dispatch` log table (who/where/what/when
  + status_token + status_url + roots_json for retry).
- Bulk action (`SendToStagingAction`) — ConfigurableActionBase
  with destination picker + note.
- Per-node "Send to staging" operation link.
- `drush content-graph:dispatch` + `content-graph:dispatch-log`.
- Status proxy at `/admin/content/content-graph/dispatches/{id}/status`
  — calls remote's `/content-graph/import-job/<uuid>` with stored
  token, renders status JSON.
- Retry from the admin listing — re-dispatches with same roots +
  destination + note.
- Storage in `private://content_graph_staging/outbound/` (hard
  requirement — refuses to fall back if not configured).
- `StagingRetentionService` on hook_cron sweeps stragglers older
  than 10 minutes.

#### Send to Staging: security hardening ✓ DONE

All six items surfaced during ad-hoc threat-modeling closed
out across three commits on `feat/stage-push`:

1. **Per-entity view-access check** — `StagingDispatcher` now
   calls `EntityInterface::access('view')` against the current
   user for every declared root, refusing the dispatch on first
   failure. Gated to the dispatcher only — `ContentPackageBuilder`
   remains a system-level service so the indexer / rebuilder are
   not affected. Drush invocations under uid 1 bypass the check
   the same way they bypass other Drupal access checks.
2. **`insecure_allowed` UX** — red INSECURE badge on the
   destinations listing, watchdog warning emitted at every
   dispatch to an insecure destination so the operational log
   feed surfaces persistent insecure config.
3. **Per-destination authorization** — new `protected` flag on
   `StagingDestination` + `dispatch to protected destinations`
   permission. Protected destinations require both the basic
   send permission AND this one. Operator flips on for prod-
   grade environments. The protected check runs BEFORE key
   resolution so unauthorized callers can't probe key config
   via error-message shape.
4. **Credential scrubbing** — dispatcher scrubs `scheme://user:pass@`
   URL credentials from logged exception messages and persisted
   `DispatchResult.error` via a regex replacement to
   `REDACTED:REDACTED`. Guzzle exception messages occasionally
   echo the full request URL; this stops basic-auth credentials
   from leaking into watchdog or the dispatch log.
5. **Source-side size cap** — new `max_package_bytes` config
   (default 500MB) refuses oversized packages before push so
   we don't pay upload cost only to time out. Protects target
   disk too.
6. **Redactor coverage** — `SensitiveFieldRedactor` now reads
   its denylist from `content_graph.redactor:field_names` via a
   `fromConfig()` factory. Operators extend via config-sync
   (`drush config:set content_graph.redactor field_names [pass,
   field_api_token, ...]`) instead of service decoration.
   Default still scrubs only the user `pass` field — anything
   else is operator-specific. README + class docblock document
   the extension contract.

### 2.2 Site Studio provider submodule ✓ DONE

Shipped on `feat/site-studio`. `content_graph_site_studio` adds:

- `CohesionLayoutProvider` claiming `cohesion_layout` entities,
  stripping derived fields (`styles`, `template`,
  `last_entity_update`) and the local `parent_id`
- `CohesionJsonReferenceWalker` parsing `[scheme:type:uuid]`
  reference tokens out of `json_values` so the closure walker
  pulls referenced media + files
- `CohesionEntityReferenceRevisionsRehydrator` for the
  `cohesion_entity_reference_revisions` field type
- 11 unit tests / 28 assertions

What's NOT in the submodule (deferred by design):

- **Component inventory sidecar (Option C).** Would help future
  migration tooling — Drupal Canvas, Optimizely transformer,
  cross-system migration. Out of scope until a real consumer
  asks. Decision rationale in chat log 2026-05-28.
- **Kernel test for full apply path.** Unit tests cover the
  walker and rehydrator in isolation. A kernel test using a
  fake cohesion_layout entity (since installing actual Cohesion
  in kernel tests is non-trivial — paid module with config
  dependencies) is on the gap list.
- **Auto-trigger `drush cohesion:rebuild` post-apply.**
  Documented as operator step instead. Auto-trigger would couple
  the import path to Cohesion's API.

Real-site validation (against energize-ct-redesign) is still
pending — kernel tests pass but the end-to-end "package this
node, ship it to another server, verify rendering works" loop
hasn't run. Equivalent to §2.3 for the async pipeline; should
get its own runbook.

#### Site Studio diagnostic gaps ✓ DONE

Originally identified during README review on 2026-05-28. Both
covered by content-preflight implementations on the
`feat/preflight-diagnostics` branch:

- **Missing-componentId preflight** —
  `CohesionComponentPreflight` walks every `cohesion_layout` /
  `component_content` payload, batch-checks referenced
  componentIds against target's `cohesion_component` config.
  Emits `missing_cohesion_component` (error) per missing id.
- **Field-UUID drift detection** —
  `CohesionFieldUuidDriftPreflight` walks each instance's model,
  collects field UUIDs in use, compares against the UUID set
  extracted from the target's component config. Emits
  `cohesion_field_uuid_drift` (warning).

Both wire through the new `ContentPreflightInterface` +
aggregator pattern (`content_graph.content_preflight` service
tag). The aggregator catches per-check exceptions so one bad
check can't suppress findings from the others.

Open extension: `cohesion_custom_style` and `cohesion_template`
references in json_values are NOT yet validated. Same code
shape — add another check service when needed.

**Context for prioritizing**: client wants to migrate AWAY from
Site Studio over time. So these diagnostics are scoped to
"support the customers who are still on it" — not to "make
Site Studio first-class indefinitely." Spend accordingly.

#### Site Studio walker: paired-key reference shape ✓ DONE

Implemented alongside componentContentId + link-form. The walker
now handles all four Cohesion reference shapes (bracket form,
componentContentId, link-form, paired-key form).

Paired-key walking uses parsed-JSON traversal (the only shape
that can't use regex because the target entity type lives in a
sibling key). 7 dedicated unit tests cover: block_content shape,
node shape, dedup, partial-key rejection, non-UUID value
rejection, malformed-JSON graceful degradation.

Built proactively against Cohesion's `ENTITY_REFERENCES` spec
because Block reference / Node reference / Media reference
(entity) / Taxonomy reference form elements are widely used on
non-ECT sites even though ECT itself doesn't exercise them.

#### Site Studio walker: implementation choice (regex vs Cohesion's own API)

The walker uses three preg_match_all passes against the json
text. The alternative is calling
`\Drupal\cohesion\LayoutCanvas\LayoutCanvas::getEntityReferences(TRUE, TRUE)`
which handles all four reference shapes (including the paired-
key form) using Cohesion's own authoritative logic.

Current trade-off (chose regex):

- **Less coupling** to Cohesion's PHP API. Cohesion has changed
  internal class signatures between major versions.
- **Faster** for the "just find references" task. Cohesion's
  method constructs the full Element tree.
- **Less complete**: paired-key form deferred.

Reasons to switch to calling Cohesion's API later:

- If Cohesion changes its serialization format and our walker
  silently misses new tokens — Cohesion maintains their walker
  so we'd inherit the fix automatically.
- If we need the paired-key form and don't want to write our
  own JSON-AST walker.
- If a customer reports false-positive or false-negative
  matches the regex doesn't handle.

Not currently a priority — the regex approach works for ECT's
data shape and the trade-off is consciously chosen.

### 2.2.5 Drupal Canvas provider ✓ DONE

Shipped on `feat/canvas` against drupalcms 2.1 install. Three
files:

- `CanvasPageProvider` (priority 40) claims `canvas_page`
  entities. Walks each component_tree item's `inputs` JSON,
  consults the Component schema reader, rewrites local
  target_ids to portable target_uuids on serialize, emits
  edges for each reference.
- `ComponentTreeFieldRehydrator` for the `component_tree` field
  type. Reverse direction: translates each item's `inputs`
  back to local target_ids via the EntityMatcher.
- `CanvasComponentSchemaReader` (interface + implementation):
  reads `Component` config entity's
  `versioned_properties.active.settings.prop_field_definitions`
  to learn which input props are entity_reference and to
  which target_type. Cached per component_id within a
  process.

8 unit tests / 26 assertions cover the rehydrator's eight
behavioral paths (happy path, multi-value, missing Component
config, unresolvable UUID, non-reference props, malformed JSON,
empty inputs).

Canvas was structurally cleaner to support than Site Studio
because:

- Tree is normalized into field items, not stuffed in one JSON
  blob → no regex walking needed
- Component config declares prop schemas explicitly via
  field_type + field_storage_settings → walker doesn't guess
- One field type to rehydrate (`component_tree`) — fully
  generic; future entity types adopting `component_tree` get
  rehydration for free

Same deploy discipline as Site Studio: Component config must
deploy via `drush cim` BEFORE pushing content. Without it, the
schema reader returns empty maps and reference props apply
unchanged (still in target_uuid shape), and components render
broken until config catches up.

Real-site validation against drupalcms 2.1 is the next step;
the existing site-studio-validation-runbook gives the right
template — needs a Canvas-specific version that exercises
component versioning and rich text format references.

#### Walker enhancement: inline drupal-media in rich text

Canvas's `text_long` props store rich text with `<drupal-media
data-entity-uuid="...">` inline embeds. The walker currently
doesn't catch these; they'd silently fail to ship the
referenced media. Add an HTML-tag walker to the provider when
a customer site exercises this pattern.

#### Walker enhancement: text_format references

Each `text_long` value carries a `format` key (e.g.
`canvas_html_block`). text_format is a config entity (deploys
via cim), not currently surfaced as an edge. Diagnostic
preflight could verify required text_formats exist on the
target — same pattern as Site Studio's componentId preflight.

#### Component versioning drift detection ✓ DONE

`CanvasComponentVersionPreflight` (in `content_graph_canvas`,
wired via the `content_graph.content_preflight` tag) walks
`canvas_page` component_tree items and surfaces two findings:

- `canvas_component_unknown_props` (warning) — content carries
  an input prop name the target's Component config does not
  declare. High-confidence drift signal: the prop literally
  isn't in `versioned_properties.active.settings.prop_field_definitions`.
- `canvas_component_version_drift` (warning) — content's items
  record a `component_version` hash the target's active version
  doesn't match. Lower-confidence; may also fire on legitimate
  version bumps mid-deploy.

Both are warnings — apply isn't blocked. Operator triages by
deploying the source's Component config via `drush cdi`.

### 2.2.6 Generic RichTextEmbedWalker ✓ DONE

Shipped on `feat/rich-text-embed-walker` (replaces task #76).
Cross-cutting walker in main `content_graph` module that
discovers `<drupal-media>` and `<drupal-entity>` HTML embeds in
rich-text values.

`RichTextEmbedWalker` (+ Interface):
- Regex-based extraction; handles container and self-closing
  tag forms, single/double/unquoted attributes, attribute
  order variance
- Deduplicates by (entity_type, uuid)
- Lowercases UUIDs for consistency with the rest of the
  closure walker's identity contract
- Cheap prefix-only pre-filter (`drupal-` substring check)
  short-circuits the regex on plain HTML

Integration in `DefaultEntityProvider`:
- Added as optional constructor arg (`?RichTextEmbedWalkerInterface`,
  default NULL) to keep out-of-tree subclasses backward-compatible
- `discoverEdges()` walks `text` / `text_long` / `text_with_summary`
  / `string_long` fields when the walker is present
- Surfaces edges with `edge_kind: rich_text_embed`, distinct
  `delta` per embed (item_delta * 1000 + per-item offset) so
  multiple embeds in one field item don't collide

UUIDs are native to the tag — no rewriting needed in either
direction. Cross-site portability is solved by Drupal's choice
to use UUIDs in `data-entity-uuid`. This walker is structurally
simpler than the others (Site Studio's regex shapes, Canvas's
schema-driven walking) because it doesn't need to translate
target_id ↔ target_uuid.

Coverage: 13 unit tests + 4 kernel tests / 41 assertions.

### 2.3 Real-site validation of the async pipeline

Now that the pipeline is feature-complete, exercise it end-to-end
on a real two-site setup. Suggested flow:

1. Spin up two DDEV stacks (or use CVENT as source + a fresh
   target).
2. Enable `content_graph` + `content_graph_remote` on both. Grant
   `apply content graph imports` to a service-account role on the
   target.
3. Configure the queue runner (systemd timer or 1-min cron) on
   the target.
4. From source: `cgxp node:uuid --output=/tmp/pkg.zip` →
   `cgia /tmp/pkg.zip --remote=… --async --wait`.
5. Verify the job lands, transitions through processing, and
   completes successfully. Check the admin UI at
   `/admin/content/content-graph/import-jobs`.
6. Exercise the failure path: send a package with a missing
   dependency, confirm preflight or apply error surfaces in the
   report.
7. Exercise the dedup path: same request_id twice, second
   resolves to the existing job_uuid.
8. Exercise the cancel path: queue a job, cancel before the
   worker claims it.

Document anything that breaks. Edge cases worth probing:
clock-skew rejection, sha256 mismatch surfacing cleanly,
recovery after killing the worker mid-apply.

### 2.4 Multilingual paragraph round-trip on real data

Pattern B (per-translation field values) is implemented and tested
in kernel; real-world validation is parked. CVENT is English-only
so it doesn't exercise this path. Find a customer site that runs
multilingual Paragraphs (Drupal i18n + Paragraphs content
translation enabled) and round-trip a translated paragraph tree.
Verify: per-translation `field_body` lands correctly, parent
pointers rebind across translations, non-translatable fields
share storage as expected.

### 2.5 Site Studio → Drupal Canvas migration submodule

**Split out of this repo.** The experimental
`content_graph_canvas_migration` and `content_graph_canvas_scaffold`
modules were removed from content_graph — their level of effort
(a full page-builder migration product) is well beyond this
module's stated goal of maintaining a graph projection. They carry
no runtime dependency on content_graph and now live and version
independently. This section is retained as design reference.

**Status:** experimental, not validated end-to-end on a real
customer site. Scoped against an active client with ~few hundred
Site Studio pages who wants to exit Cohesion.

#### Product positioning: data-portability escape hatch

This is **NOT** a tool that promises visual fidelity. It is **NOT**
a "rebuild your Cohesion site as a Canvas site that looks the same"
tool. It is a one-way **data escape hatch from page-builder lock-in**:

> When you decide to exit Site Studio, your structured content
> data — every component instance, every field value, every
> reference — comes with you, not just the rendered HTML. The
> visual rebuild is on your terms.

That framing matters for scope: visual regression isn't required,
theme work is bounded ("write SDC components that read this data
shape, however you want them to look"), and the "100% data integrity"
claim becomes defensible (verifiable per-page, see Phase 6.5).

#### Why this is feasible (foundations validated 2026-06-02)

Both ends of the pipeline are now validated end-to-end on real data:

- Site Studio walker (`CohesionJsonReferenceWalker`) — round-tripped
  a real homepage through export → import on 2026-06-02.
- Canvas serializer (`CanvasPageProvider` + `ComponentTreeFieldRehydrator`)
  — same date, same milestone.
- Custom field type walking — the `FieldTypeClassifier` fix landed
  walks `cohesion_entity_reference_revisions` via class inheritance,
  proven on the real homepage.
- Graph projection has every reference indexed as an edge — query-able
  without re-parsing blobs.

The migration tool reuses all of this. The conversion problem
reduces to "translate one validated data shape into another
validated data shape" rather than "build everything from scratch."

#### Authoritative Canvas entity model (verified against drupal-canvas contrib)

Canvas's entity types, all using `component_tree`:

| Canvas entity | Type | Holds |
|---|---|---|
| `canvas_page` | **Content** | Page-level content with its own component_tree |
| `pattern` | **Config** | Reusable component_tree fragment, deploys via cim |
| `content_template` | **Config** | Per-entity-type view-mode display (replaces Layout Builder display) |
| `component` | **Config** | SDC component definition (prop schema, version) |

**There is NO `Section` entity in Canvas** — that's likely an older
Canvas-naming-era artifact. Cohesion's `component_content` (content
entity, editor-editable, referenced from multiple layouts) has no
exact 1-to-1 equivalent. Three viable migration targets:

| Strategy | Canvas target | When to use |
|---|---|---|
| **`pattern`** | Pattern config entity | Static reusable content (global CTA card, footer block). Deploys via cim; editors can place but not edit the pattern's data. |
| **`canvas_page`** | New canvas_page per source | Genuinely editor-shared content; preserves reusability via entity_reference + editor-side editability. |
| **`inline`** | Dereference + inline into host's component_tree | When content was reused-by-reference but not semantically shared. Denormalizes the data. **Default.** |

Default to **`inline`** because most real-world componentContent
usage in Cohesion sites is reuse-by-reference (a Cohesion implementation
detail), not semantic sharing. Inlining produces simpler post-migration
data. `pattern` and `canvas_page` strategies are available per
component_content type via the mapping registry.

#### What is automatable vs what's irreducible

**Automatable in the submodule:**
- Inventory / audit (component frequency, reference fan-out, dead components)
- Mapping registry (Cohesion field UUID → Canvas SDC prop name)
- Content converter (cohesion_layout → canvas_page with component_tree)
- componentContent strategy router (pattern / canvas_page / inline)
- Drush command with --dry-run + per-page reporting
- **Per-page integrity verification** with auditable score (Phase 6.5)

**Manual, irreducible theme work (per Cohesion component):**
- Author the SDC Twig template + Component config (prop_field_definitions)
- Port CSS / JS for the component
- Decide what to do with Cohesion-specific value types (spacing tokens,
  icon pickers, responsive values) — themer's SDC reads them however
  they want; tool just delivers the raw value as a string

The mapping is a one-time per-component-pair cost; the converter
runs N times until clean.

#### Build phases (~14-16 days tooling effort)

**Phase 0 — Inventory** (1-2 days; ships independently of theme work)

`drush content-graph:cohesion-inventory` produces the audit report
from the existing graph projection:
- Distinct componentIds in use + frequency
- Distinct cohesion_custom_style + cohesion_template references
- Field-type signatures per component
- Reference fan-out per layout
- Orphan components (configured but unused)
- Sample json_values dump per component for themer reference

Pure read against the existing graph. No new tables, no Canvas
dependency. Ships first; lets the customer scoping conversation
use real numbers.

**Phase 1 — Foundations** (~3 days) ✓ DONE (generalized shape)

- `CanvasMigrationMapping` config entity in the
  `content_graph_canvas_migration` submodule. Fields: id, label,
  **source_builder** (cohesion / layout_builder / paragraphs /
  bricks — discriminator), source_type_id, canvas_component_id,
  field_mapping, slot_mapping, prop_defaults,
  component_content_target_strategy. v1 only supports
  `source_builder=cohesion`; other walkers are deferred until each
  source builder's walker lands, no schema changes needed when they
  do.
- Admin CRUD UI at `/admin/config/content-graph/migration-mappings`.
- `CanvasMigrationMappingRegistry` service with
  `findBySource($builder, $typeId)`, `allFor($builder)`, and
  `missingFor($builder, $referencedIds)`. Two-level index keyed by
  `(source_builder, source_type_id)` so different builders can have
  identically-named source types without colliding.
- 9 unit tests covering builder-scoped lookups + diff logic.

**Phase 1.5 — Mapping-authoring assist** (~5-6 days, split into three sub-phases that ship independently)

The structural mapping between Site Studio and Canvas is clean:
**form elements become props, dropzones become slots**. Once that
parlance is established, the per-component mapping authoring is
mostly mechanical — and tractable to automate.

Three sub-phases of increasing ambition:

- **1.5a — Source component dropdown** (~1 day) ✓ DONE
  Source_type_id widget renders as a select populated from
  installed `cohesion_component` configs when source_builder=cohesion
  AND Cohesion is installed. Falls back to textfield for builders
  whose walkers don't exist yet (LB, Paragraphs, Bricks).

- **1.5b — Per-component "Suggest" button** (~3 days)

  *Built around a pluggable ComponentPropMapper registry, NOT a
  hardcoded translation table.* Every customer site that's been on
  Cohesion for any length of time has at least one custom form
  element built to solve some specific need. A hardcoded table
  makes those custom elements a "wait for upstream" blocker.
  Plugins make them a 20-line extension in the customer's own
  module.

  Naming: `ComponentPropMapper` is deliberately builder-agnostic.
  v1 only ships Cohesion source plugins, but the same plugin point
  serves future Layout Builder, Paragraphs, and Bricks walkers —
  each contributes its own per-source-builder mappers without
  collision (see `appliesTo` signature below). Uses Canvas's
  `prop` vocabulary because the output is always a Canvas SDC
  prop schema fragment regardless of source.

  **`ComponentPropMapperInterface`** + `#[ComponentPropMapper]`
  attribute. Each plugin declares which `(source_builder,
  source_element_type)` pairs it handles and returns a suggested
  Canvas SDC prop schema fragment. Plugin manager picks first-
  applicable by priority — higher priority wins, so custom
  mappers can override built-ins for site-specific interpretations.

  Plugin contract:

  ```php
  interface ComponentPropMapperInterface {

    /**
     * Returns TRUE when this mapper handles the given source
     * element type for a specific source builder.
     *
     * Source-builder-aware so a single plugin manager serves all
     * supported builders. A Cohesion-specific mapper checks
     * $sourceBuilder === 'cohesion'; a Paragraphs-specific one
     * checks $sourceBuilder === 'paragraphs'. No collision; clean
     * scoping.
     */
    public function appliesTo(string $sourceBuilder, string $sourceElementType): bool;

    /**
     * Returns the suggested Canvas SDC prop schema fragment.
     *
     * Output goes verbatim under `props.properties.<prop_name>`
     * in the generated SDC schema.
     *
     * @param array<string, mixed> $sourceElement
     *   The full source element record (label, defaults, options,
     *   cardinality, type). Lets mappers produce richer
     *   suggestions than a type-only lookup would.
     *
     * @return array<string, mixed>
     */
    public function suggestProp(array $sourceElement): array;

  }
  ```

  Plugin sees the FULL source element (label, defaults, options,
  cardinality), not just the type — lets mappers produce richer
  suggestions like emitting a Canvas enum with the same options
  when the source is a select with known choices.

  Ships with built-in plugins covering Cohesion's common form
  element types (one per row of the translation table below).
  Each built-in is small (~20 lines) and has a unit test. Custom
  modules ship additional plugins for site-specific types.

  **Fallback for unmapped types**: when no plugin claims a
  Cohesion form element type, the suggester emits
  `{type: string, title: <label>, '#requires_review': true}` and
  logs at notice level. Operator sees a flagged suggestion
  rather than silent omission.

  **Supporting pieces:**

  - `CohesionComponentSchemaReader` parallel to the existing
    Canvas one. Walks `cohesion_component.json_values` and emits
    a normalized `(field_uuid, field_type, label, is_multi)` list
    + `(dropzone_uuid, name)` list. Passes the full element record
    to plugins so they can inspect labels / options / defaults.
  - `MigrationMappingSuggester` service. Iterates source elements,
    dispatches to plugin manager per type, assembles suggested
    SDC schema YAML + pre-populated `field_mapping` /
    `slot_mapping`.
  - "Suggest mappings" button on the migration mapping form.
    Click → run suggester for the selected source+target pair →
    fill the textareas with `# AUTO:` line prefixes so operator
    sees what's suggested vs operator-authored.

  **Adjacent extension points worth noting but defer**:

  - `CanvasPropConsumerInterface` — symmetric plugin point for
    the Canvas TARGET side, for cases where the inference walks
    an existing target Component to figure out what shape it
    expects. Build when first customer needs it.
  - `hook_canvas_migration_suggestion_alter()` — fires after all
    plugins have run; lets a module post-process the whole
    suggestion as a cross-cutting tweak ("all our headings
    default to h2"). Hooks earn their place as alteration
    points; plugins earn theirs as registration points.

  **HTML attribute mapping** (~0.5 day extension, contract change):

  Site Studio components support per-component HTML attribute
  configuration (class, id, data-*, aria-*) that lands on the
  rendered wrapper. Canvas's equivalent is opt-in by the SDC
  author: a prop typed as `object` (or as Drupal's `Attribute`
  type) that the SDC twig renders via
  `{{ create_attribute(wrapper_attributes) }}`. Code Components
  consume the same shape from the JS side.

  To route it:

  1. Add one optional field to `CanvasMigrationMappingInterface`:
     `attribute_target: <prop_name>` (single string, NULL when no
     attribute prop is declared on the target).
  2. `InstanceConverter` detects Site Studio's `attributes`
     config on the source instance and, when `attribute_target`
     is set, writes the `{name: value}` map into the named target
     prop. When unset, the attributes are added to
     `InstanceConversionResult.droppedFields` with reason
     `no_attribute_target_declared` so Phase 6.5's integrity
     verifier records them.
  3. `MigrationMappingSuggester` auto-detects an attributes-
     shaped prop on the target SDC (heuristic: prop name matches
     `attributes`/`wrapper_attributes`/`*_attributes` OR type is
     declared as Drupal's Attribute) and pre-fills
     `attribute_target` in the suggestion.

  Honest line for the customer pitch: "if you want HTML attribute
  fidelity, your SDC must declare an attributes prop — we'll point
  you at exactly which components need one."

  Worth pinning in an ADR (low confidence ~55% on whether to write
  one — small contract extension, but it does change the mapping
  shape).

- **1.5c — Bulk bootstrap** (~2-3 days)
  `drush content-graph:canvas-migrate:bootstrap` command. Walks
  every Cohesion component referenced in the graph projection
  (Phase 0's inventory already finds these), runs the per-
  component suggester for each, and writes:
   - Draft `CanvasMigrationMapping` configs (status=auto) for
     each, linked to suggested target component ids
   - Component scaffolds in one of two target flavors (see
     `--target` flag below)
   - A confidence-scored report: high (clear type match),
     medium (operator review), low (Cohesion-specific type
     requires decision — spacing tokens, icon pickers, etc.
     pass through as raw strings; themer's SDC decides what to
     do with them)

  Output is a complete skeleton: every Canvas component scaffold
  + every mapping. Themer/front-end dev focuses on the rendering
  layer (Twig+CSS for SDC, JSX for Code Components). Operator
  reviews and approves the auto-generated configs.

  **`--target=sdc|code` flag (default: sdc).**

  Same prop/slot inference for both targets — the difference is
  the rendering layer the scaffolder writes:

  - `--target=sdc` (default). For each Cohesion component, emits:
    - `<theme>/components/<name>/<name>.component.yml` — SDC schema
      with props (from ComponentPropMapper) and slots (from
      dropzones)
    - `<theme>/components/<name>/<name>.twig` — Twig skeleton
      that destructures the props in a minimal placeholder
      layout for the themer to iterate on
    - Optional `<name>.css` stub
  - `--target=code` (opt-in). For each Cohesion component, emits:
    - `<module>/config/install/canvas.js_component.<name>.yml`
      — js_component config entity carrying machineName, name,
      props (same JSON-schema shape SDC uses — props are
      portable between targets), slots, and `js.original`
      containing a JSX skeleton (`.jsx`, no TypeScript for v1)
    - The JSX skeleton destructures props/slots inside a single
      `<div>` wrapper, with one `<div>` per prop/slot echoing the
      value — no semantic HTML, no styling, no aria, nothing
      opinionated. Front-end dev iterates from there.
  - One root `README.md` at the output directory level
    covers the whole batch — compile-on-import callout, target
    explanation, and per-component listing. Not one README per
    component.

  **Why expose both targets:** some teams have front-end
  specialists who prefer JSX/React over Twig — for them, Code
  Components feel more native and frictionless. Same migration
  pipeline, same prop inference; only the rendering technology
  differs. SDC is the safe default because it has no build step
  and is fully server-rendered; Code Components are best for
  teams that already have a JS-first front-end practice.

  **Confirmed by reading Canvas: Code Components ARE config
  entities.** `js_component` config travels through standard
  Drupal config sync (`drush cim`/`cdi`) just like any other
  config. Exported keys: `machineName`, `name`, `props`,
  `required`, `slots`, `js`, `css`, `dataDependencies`. The
  scaffolder writes the YAML config to a module's
  `config/install/` directory; on the target site,
  `drush en <module>` (or `drush cim` after staging) makes the
  Code Components show up in Canvas immediately. No build step
  needed at import time — Canvas compiles the JSX on save and
  caches the compiled output.

  **What this is NOT:** a way to ship a pre-built JS bundle.
  The scaffolder emits SOURCE (JSX in `js.original`); Canvas's
  own toolchain compiles on save. If a customer needs a
  pre-compiled artifact for security review, that's a separate
  follow-up. For migration scaffolding purposes, source-only
  output is the right primitive.

  **Cross-target migration paths**: an SDC and a Code Component
  with identical prop names are interchangeable from the
  mapping registry's perspective (both produce the same
  `component_id` → prop shape). A team can start with SDC and
  later swap to Code Components without re-authoring mappings,
  or vice versa.

**Field-type translation table** (used by 1.5b + 1.5c):

| Cohesion form element | Suggested Canvas prop |
|---|---|
| Text input | `{type: string, title: <label>}` |
| Textarea / WYSIWYG | `{type: string, title: <label>}` (themer adds `format: html` if appropriate) |
| Number | `{type: number, title: <label>}` |
| Checkbox / toggle | `{type: boolean, title: <label>}` |
| Select with options | `{type: string, enum: [...], title: <label>}` |
| Media picker | `{$ref: json-schema-definitions://canvas.module/image, title: <label>}` |
| Link | `{$ref: json-schema-definitions://canvas.module/link, title: <label>}` |
| Entity reference (node/term) | `{$ref: ..., title: <label>}` (target_type hint from source) |
| Color picker | `{type: string, title: <label>}` (hex passes through) |
| Cohesion-specific (spacing tokens, icons, responsive) | `{type: string, title: <label>}` — value passes through; themer decides |
| Dropzone | Slot at same name (or operator-edited slot name) |

**The bigger pitch this unlocks:**

> Run our bootstrap command. We generate every Canvas Component
> scaffold and every mapping config from your current Site Studio
> data. Your themer focuses on Twig + CSS — nothing else. We
> verify per-page that 100% of your content data made it across.

That's the customer-facing value prop when 1.5c lands. Reduces
the engagement from "5-month manual rebuild" to "5-week tool-
driven migration with theming refinement."

**Phase 2 — Field-level converter** (~4-5 days)

- `InstanceConverter` — model[uuid] map → Canvas inputs JSON via mapping
- `ReferenceValueTranslator` — four Cohesion reference shapes →
  Canvas's `{target_uuid, target_entity_type}` shape
- Field-type sanity checks (multi-value cardinality, required props,
  missing mappings)
- Unit tests with fixture data; no Canvas runtime needed

**Phase 3 — Tree converter** (~3 days)

- `TreeConverter` — Site Studio's nested canvas tree → Canvas's
  flat component_tree with parent_uuid + slot
- Component version lookup (read target's
  `versioned_properties.active.id` for each component_id)
- Mapping-miss modes: skip / placeholder / error

**Phase 4 — Reference + componentContent bridging** (~2.5-3 days)

Branches on the mapping's `component_content_target_strategy`:
- `inline` — dereference + copy data into host's component_tree
- `pattern` — write a Canvas Pattern config entity, reference from host
- `canvas_page` — write a separate canvas_page, reference from host

Plus: drop `cohesion_custom_style` / `cohesion_template` references
with logged warnings (theme work, not data work).

**Phase 5 — Bulk runner** (~2 days)

`drush content-graph:cohesion-convert`:
- `--dry-run` — print plan, write nothing
- `--limit=N` — process N layouts
- `--mode=side-by-side|in-place` (default side-by-side)
- `--unmapped=skip|placeholder|error`
- Per-page progress + outcome reporting

**Phase 6 — Verification** (~1-2 days)

`drush content-graph:cohesion-convert-verify`:
- Every component_id resolves to an existing Canvas Component config
- Every component_version matches the target's active version
- Every input prop name is declared in target's `prop_field_definitions`
- Every target_uuid resolves to a real entity on this site
- Reuses existing `CanvasComponentVersionPreflight` +
  `CohesionComponentPreflight` infrastructure

**Phase 6.5 — Integrity verification (NEW — central to the contract)** (~2 days)

`ContentIntegrityVerifier` service computes per-page integrity score
after each conversion. Compares source cohesion_layout vs target
canvas_page along three dimensions:

- **Instance-count match**: source instance_count == target component_tree_item_count
- **Reference-set equality**: source reference_uuids set == target reference_uuids set
- **Scalar-value match per mapped field**: every source field value
  is reachable in target inputs

Per-page outcomes:
- `100%` (clean — pass)
- `99%` etc (one or more operator-acknowledged drops — pass with note)
- `FAIL` (mismatch — page marked needs-review, conversion incomplete)

The tool **refuses to mark a conversion "complete"** until every
page is either 100% or operator-acknowledged. This is the auditable
proof of the data-integrity contract — customer can hand the per-page
integrity log to auditors.

**Phase 7 — Documentation** (~1 day)

- Customer-facing pitch (data portability, not visual fidelity)
- Operator runbook (configure mappings → run inventory → run convert →
  run verify → run integrity verifier → cut over)
- Themer guide (the SDC contract: read this data shape, freedom on
  visual rendering)
- Risk catalogue: lossy field types, custom_style drops, componentContent
  strategy choices

**Phase 8 — Replatform integration** (~2-3 days)

The canvas_migration submodule and content_graph's existing package
export/import compose into a complete **clean-replatform pipeline**.
Convert legacy → Canvas on the source site; export the
freshly-minted canvas_page entities; install destination on a NEW
Drupal site with zero legacy module debt. Two tools, one pipeline,
two independent receipts (per-page integrity score + package
checksum).

The pieces that make this real already exist independently — Phase 5
delivers `migrate:import cohesion_to_canvas`; Phase 6.5 delivers the
integrity verifier; `content_graph_canvas`'s `CanvasPageProvider`
+ `ComponentTreeFieldRehydrator` already serialize and rehydrate
canvas_page entities for portable transport. Phase 8 ties them
together with three small pieces of glue:

1. **Replatform gate — integrity-verifier-blocked exports**

   Add a `content_graph` package-builder hook that consults the
   canvas_migration_run table when canvas_page entities are about to
   ship. If any source page has an unacknowledged integrity drop, the
   export refuses with a structured error:

   > "5 canvas_pages have integrity-FAIL; resolve with
   >  `canvas-migrate:acknowledge <uuid>` or pass `--allow-unverified`
   >  to override."

   Same auditable-contract logic as Phase 6.5, extended to the
   transport boundary. Operator can't accidentally ship an
   unverified page off the source site.

2. **Replatform orchestration command**

   A single drush command bundles the steps so the operator runs ONE
   command instead of three:

   ```
   drush canvas-migrate:replatform-export \
     --output /path/to/package.zip \
     [--skip-verify] [--allow-unverified] [--with-config]
   ```

   Steps:
   - Runs Phase 6.5 integrity verification across all converted
     canvas_pages (unless `--skip-verify`)
   - Walks canvas_page entities as the seed entity type into the
     existing package builder
   - Pulls in referenced media, files, and (with `--with-config`)
     the SDC Component config entities the canvas_pages depend on
   - Emits one bundled `.zip` with checksum

   Output: a single replatform-package.zip ready to ship to the
   destination.

3. **Destination-side documentation + test**

   The clean install procedure on the new site:
   - Install Drupal + Canvas + content_graph (no Cohesion, no Site
     Studio, no migration submodule needed)
   - Optionally `drush cim` to deploy the SDC Component config
     (if `--with-config` was used at export, this is bundled in
     the package; otherwise deploy separately)
   - `drush content-graph:import /path/to/package.zip` via existing
     content_graph import workflow
   - canvas_page entities land with full integrity

   End-to-end kernel test: fixture cohesion_layout → migrate →
   verify → export package → spin up a second Drupal kernel (no
   Cohesion installed) → import package → assert canvas_page
   contents match the original source structure.

**What this is NOT**: a new conversion tool. The conversion
(Phase 5) and verifier (Phase 6.5) and exporter
(`CanvasPageProvider`) do the actual work — Phase 8 is the wiring
that turns "three tools" into "one auditable pipeline."

**Customer-facing framing**:

> Two-stage migration with auditable hand-offs. Stage 1
> (canvas_migration) proves 100% data fidelity at conversion.
> Stage 2 (content_graph package) proves 100% transport integrity
> via package checksums. Destination site starts clean — no
> legacy modules, no dead dependencies, no Cohesion to maintain.
> Auditable contract end-to-end.

**Why this matters strategically**: changes the product
positioning from "we converted your pages" (in-place tool) to "we
replatformed your site cleanly with proof at every boundary"
(pipeline). Replatform is a bigger budget conversation than
conversion, and the destination-is-clean property is a material
benefit for compliance, security review, and long-term
maintenance cost.

**Dependencies**:

- Phase 5 (canvas_migration run records — exist after Phase 5)
- Phase 6.5 (integrity verifier — Phase 8 reads its findings)
- Existing `CanvasPageProvider` + `ComponentTreeFieldRehydrator`
  (done, on `feat/canvas` branch)
- Existing content_graph package builder + content_graph import
  workflow (done)

#### Effort summary

| Phase | Effort | Blockers |
|---|---|---|
| 0. Inventory | 1-2 days | None — ships now |
| 1. Foundations | 3 days | None |
| 2. Field converter | 4-5 days | Phase 1 |
| 3. Tree converter | 3 days | Phases 1, 2 |
| 4. References + componentContent | 2.5-3 days | Phases 2, 3 |
| 5. Bulk runner | 2 days | Phase 3 |
| 6. Verification | 1-2 days | Phase 5 |
| 6.5. Integrity verifier | 2 days | Phase 6 |
| 7. Documentation | 1 day | Whole thing |
| 8. Replatform integration | 2-3 days | Phases 5, 6.5 + existing CanvasPageProvider |
| **Total tooling** | **~21-25 days (~4-5 weeks focused)** | |

Plus per-component theme work (4-20 hours per component, customer's
themer, scales with library size — but bounded by data-portability
framing).

#### Open decisions left for customer engagement

- **Side-by-side vs in-place conversion**: side-by-side default
  (new canvas_page next to source, A/B compare, cutover when satisfied).
  in-place available as a flag.
- **componentContent strategy default per type**: `inline` is the
  recommended default; operator overrides per-type to `pattern` or
  `canvas_page` based on customer's actual reuse patterns.

#### Customer pitch

> Site Studio → Canvas data migration. We extract every component
> instance, every field value, every reference from your Site Studio
> content and write equivalent canvas_page entities. Visual rebuild
> is your themer's call — they write SDC components that read the
> migrated data. We verify per-page that 100% of the data made it
> across, and we refuse to mark any conversion "complete" without
> operator sign-off on any explicit drops.

Honest, defensible, bounded contract. Distinguishes the tractable
(data) from the manual (theme).

#### Risks I'd flag explicitly to the customer

1. **Field-type fidelity is lossy.** Cohesion's spacing tokens, icon
   pickers, responsive values pass through as strings; the SDC
   component does what it wants with them. Lossless data-wise,
   semantically lossy.
2. **componentContent strategy default matters.** `inline` is safe
   for one-time migrations; `pattern` preserves reusability but
   commits to Canvas's config-vs-content boundary; `canvas_page`
   preserves editor-side editability but creates many pages.
3. **Multi-value cardinality mismatches** in field mappings are
   tool-detectable and logged; operator decides whether to truncate,
   re-map, or fail.
4. **Custom_style + template references drop with warning.** Theme
   work, not data work. Customer's themer rebuilds via SDC libraries.

#### Recommended starting point

**Build Phase 0 (inventory) first, standalone.** 1-2 days. Runs
against the customer's existing site immediately, no Canvas dependency.
Lets the engagement scoping conversation start with real numbers:
"you have 27 active components, 5 account for 70% of usage, here's
the port order."

**Then Phases 1-7 as a single branch over the following ~4 weeks.**
Build with the customer's actual component list. Themer ports one
representative SDC component pair early to validate the converter
end-to-end against real Canvas data. Iterate from there.

---

## 3. Background roadmap

Lower-leverage but tracked so they're not lost.

### 3.1 Headless graph API with role-aware access

`.plan/content-graph-headless-api.md` (outside the module repo).
Expose the projection to Next.js, mobile apps, etc. Read-side
only; complements the promotion-package workflow.

### 3.2 Neo4j sync submodule

`.plan/content-graph-neo4j-sync.md` + `feat/neo4j` branch already
exists. Mirror entities + edges into Neo4j for graph analytics
(reachability queries, orphan detection, ranking). Pairs with the
DDEV Neo4j add-on (separate repo).

### 3.3 ArangoDB sync submodule

`.plan/content-graph-arangodb-sync.md` + `feat/arrango` branch.
Peer to Neo4j; ArangoDB's multi-model (document + graph) shape
suits sites that want both content access and graph traversal in
one store.

### 3.4 Rust `.episerverdata` transformer

Out-of-module project. Separate Cargo workspace. Reads our
package zips, emits Optimizely's `.episerverdata` format via a
declared mapping contract. Discussed in chat 2026-05-27. Pieces:

- `epitrans-core` — contract-driven transformer engine
- `epitrans-contract` — TOML/YAML contract loader with typed
  schema
- `epitrans-cli` — `epitrans transform input.zip output.episerverdata
  --contract contracts/customer.toml`
- `epitrans-tests` — golden-file tests

The hard part isn't the Rust; it's the per-customer contracts
(bundle → ContentType mapping, field → property mapping, page-
tree placement rules, behavior plugin handling).

---

## 4. Paragraphs submodule v2+

Already documented as "out of scope" in
`modules/content_graph_paragraphs/README.md` but listed here for
single-source visibility:

- **Per-revision pinning of nested paragraphs.** The rehydrator
  pins to the latest local revision; matching by content_hash to
  pick "the equivalent revision" is v2 work.
- **`paragraphs_library` support.** Library items use a wrapper-
  entity pattern; would need a dedicated provider submodule
  (`content_graph_paragraphs_library`?) to round-trip the
  wrapper-aware shape correctly.
- **Per-paragraph behavior plugin migration.** Behavior plugin
  config in `behavior_settings` is plugin-ID-coupled. If the
  target site has different behavior plugins installed, the
  round-trip silently breaks. Same caveat applies to LB
  component plugins and is a governance concern, not something
  the module can fully enforce.

---

## 5. Async pipeline v2+

Explicitly out-of-scope items from
`.plan/content-graph-async-import.md` that we may revisit when
demand justifies:

- **Webhook callbacks.** Replace polling with outbound POST from
  target → source on terminal status. Adds outbound auth, retry,
  signing, replay defenses. Defer until an operator asks.
- **Mid-job cancellation.** v1 cancels only `queued`. Cancelling
  `processing` requires the applier to be cooperatively
  cancellable, which it isn't today.
- **Resumable uploads (tus.io).** Single-POST in v1. Adds value
  when packages routinely exceed 100 MB AND the link is lossy.
  Under ADR 0001 (out-of-band assets) this is unlikely to matter
  in practice.
- **Multi-target broadcast.** Source-side fan-out to N targets in
  parallel. External Drush wrapper can do this; not a module
  concern in v1.
- **Symfony Messenger migration.** ImportJobConsumer is already
  transport-agnostic; the migration is small. Revisit when Drupal
  core's Messenger integration is widely deployed.
- **Parallel workers.** v1 single-worker. Multi-worker needs
  proper lock service on top of the job row, plus accurate
  concurrency testing.
- **Encryption at rest.** Filesystem-layer concern; defer to the
  operator (LUKS / KMS-backed S3 / etc.).
- **SIEM integration.** Streaming audit log to external SIEM.
  Drupal watchdog + the job table are the v1 source of truth.

---

## 6. Smaller hygiene items

All four closed out 2026-07-27.

- **Concurrency test for SELECT FOR UPDATE.** ✓ DONE.
  `ImportJobStoreConcurrencyTest` opens a second, independent
  database connection standing in for a second worker: worker B
  holds the job row lock inside an open transaction while worker
  A (the store) attempts the same claim under a one-second
  `innodb_lock_wait_timeout`. A observing a lock-wait timeout
  proves the two claimants serialize on the row lock rather than
  both transitioning the job. MySQL / MariaDB only; skips on
  SQLite, where whole-database serialization makes the scenario
  meaningless.
- **AsyncRemoteImportClient unit tests.** ✓ DONE.
  `AsyncRemoteImportClientTest` mocks the Guzzle client and pins
  the outbound shape of all four methods: POST multipart fields
  (package stream, package_sha256, request_timestamp,
  rollback_on_failure, optional request_id / note), the
  `X-Content-Graph-Status-Token` header on GET without basic
  auth, the DELETE carrying both auth and token, URL-encoding of
  the job uuid in the path, and the error paths (non-success
  status, transport failure, non-JSON body). 13 tests.
- **Pre-existing AssetTransferTest cleanup warning.** ✓ DONE
  (investigated, no code change warranted). Not a cleanup-ordering
  bug: both tests release their files in `finally` blocks and the
  kernel teardown wipes the test site. The recurring noise was
  deprecation output. The `#[RunTestsInSeparateProcesses]`
  deprecation is now fixed (see below). One deprecation remains
  and is NOT specific to this test: passing the mode as an integer
  to `fetchAll(\PDO::FETCH_ASSOC)` is deprecated in 11.2. Fixing
  it module-wide is a separate item blocked on a decision, because
  the `FetchAs` enum replacement only exists in 11.2+ and adopting
  it drops the module's stated 10.2 support.
- **Drupal 11.3+ #[RunTestsInSeparateProcesses] attribute.** ✓ DONE.
  Added the attribute plus its use import to all 42 kernel test
  classes across the main module and submodules. The deprecation,
  which fires now on 11.3 rather than only at 12.0, no longer
  appears.

## 7. Resolved 2026-07-27: Drupal 10 dropped, fetchAll deprecation cleared

- **fetchAll integer-mode deprecation, module-wide.** ✓ DONE.
  Decision taken: drop Drupal 10 (end of life December 2026) rather
  than carry a compatibility shim. The whole module family now
  requires `^11.2 || ^12` (both `.info.yml` and `composer.json`).
  With 11.2 as the floor the `FetchAs` enum is always present, so
  all 14 `fetchAll(\PDO::FETCH_ASSOC)` sites now pass
  `FetchAs::Associative` directly, no DeprecationHelper needed. End
  users are responsible for keeping their site on a supported core
  version.

The deprecations that still appear when the kernel suite runs come
from the contrib Key module (attribute discovery, `@EntityType`
annotations) and core internals reached through it, not from
content_graph code.
