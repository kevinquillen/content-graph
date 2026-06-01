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

Last updated 2026-05-28 — async pipeline merged through Phase 7.

---

## 1. Open ADR 0002 commitments

These were promised in the async-pipeline security posture ADR but
haven't been wired into code. Each one is small but materially
affects the security claims of the pipeline.

### 1.1 Zip-bomb mitigations in the package validator

ADR 0002 §3 commits to:

- Max decompressed size: 2 GB (config-overridable)
- Max file count: 50,000 entries
- Max compression ratio refuse > 1000:1
- Stream-decompress per-entry; never extract the full zip to disk

Today the validator probably trusts the zip's announced sizes.
A maliciously crafted 200 KB zip can decompress to terabytes,
filling disk before the apply even starts. Needed in the
package validator's pre-apply step before any entity work.

**Where:** `src/Import/PackageValidator.php` (or its equivalent —
audit which class actually owns format validation).
**Tests:** synthetic zip bomb fixture (small file, claimed huge
decompressed size) → 422 reject.

### 1.2 Path traversal canonicalization

ADR 0002 §4 commits to canonicalizing asset URIs and entity
payload paths at receive time, rejecting anything resolving
outside the configured private:// parking directory or asset
roots.

`AsyncImportController::receive()` builds `package_uri` server-
side from `job_uuid`, so the parking-path side is safe. The
GAP is at apply time: an attacker-controlled package could
contain entity payloads with file URIs that escape the asset
root.

**Where:** `EntityApplier` when binding File entities, or in the
package validator if we want to catch it earlier.
**Tests:** package with a file payload claiming `../../etc/passwd`
or a `php://` URI → reject with `path_traversal_attempt`.

### 1.3 Sensitive-field redactor checklist doc

ADR 0002 §8 says the sensitive field redactor is opt-out via
config, with a documented checklist for site builders to follow
when adopting the module: enumerate fields, classify which are
secrets, extend `content_graph.sensitive_fields`.

The MECHANISM exists; the DOC doesn't. Site builders adopting
the module need a 1-page guide.

**Where:** `docs/sensitive-field-checklist.md` or inline in the
main README.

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

- **Concurrency test for SELECT FOR UPDATE.** Kernel tests
  exercise the sequential equivalent ("second call observes
  status changed"). True concurrent claim from two workers needs
  process-level parallelism — possibly a phpunit-with-pcntl
  setup, or moved to functional/D8-like with two separate Drush
  invocations.
- **AsyncRemoteImportClient unit tests.** Mock the Guzzle
  client, verify the multipart body shape, the X-Content-Graph-
  Status-Token header on GET, the DELETE call structure. Today
  the client is exercised only by the controller's POST
  receiving path, not its outbound shape.
- **Pre-existing AssetTransferTest cleanup warning.** Has been
  surfacing for months. Worth a 30-minute investigation to see
  whether it indicates a real cleanup-ordering issue or just a
  noisy test that needs an `@cleanup` annotation.
- **Drupal 11.3+ #[RunTestsInSeparateProcesses] attribute.** Core
  is warning that kernel tests must add this attribute in 12.0.
  All our kernel tests are affected. Mechanical fix, but worth
  doing before the next major Drupal upgrade.
