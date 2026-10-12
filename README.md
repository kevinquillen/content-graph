# Content Graph

A sidecar graph projection of Drupal content entities. Drupal remains the
source of truth; the projection is an indexed graph used for recursive
dependency discovery, content packaging previews, and future
import/export/snapshot workflows.

The full design and roadmap live in `.plan/content-graph.md` and
`.plan/content-graph-promotion.md` at the project root.

## Architecture

```
Drupal entity storage
  ↓ entity_insert / entity_update / entity_delete (OOP hooks)
ContentGraphManager → queue: content_graph_index
  ↓ ContentGraphQueueWorker
GraphIndexer
  ↓ writes to
content_graph_entity / content_graph_revision /
content_graph_edge / content_graph_asset
  ↑ reads from
GraphTraversal · GraphLiveIndexer · ContentGraphEntityPreviewController
```

The graph tables live on either the default Drupal database or a sidecar
connection named `content_graph` if one is declared in `settings.php` — see
`GraphDatabase::connection()`.

### Per-entity JSON document

`content_graph_entity` also stores each entity's normalized + redacted
payload as JSON in the `document` column. Same shape as the
[ArangoDB submodule](modules/content_graph_arangodb/README.md)'s
`cg_entities` document body, so parsing code that targets either
backend works against both:

```json
{
  "entityType": "node",
  "uuid": "0b6af32e-…",
  "drupalId": "42",
  "bundle": "article",
  "label": "Hello world",
  "langcode": "en",
  "contentHash": "f4c1…",
  "fields": {
    "title": { "type": "string", "values": [{ "value": "Hello world" }] },
    "field_body": { "type": "text_long", "values": [{ "value": "…" }] }
  }
}
```

Stored as `text` size `big` (`longtext` on MySQL, `text` on PostgreSQL/SQLite)
for portability. Sites that want JSON path indexing on MySQL can run
`ALTER TABLE content_graph_entity MODIFY document JSON;` post-install —
the payload format doesn't change. On PostgreSQL, `ALTER COLUMN
document TYPE jsonb USING document::jsonb;` gives you `jsonb` semantics
with the same trick.

Read pattern:

```php
$rows = \Drupal::service('content_graph.database')
  ->rows('content_graph_entity', ['entity_type' => 'node', 'uuid' => $uuid]);
$document = json_decode($rows[0]['document'] ?? '', TRUE);
// $document['fields']['title']['values'][0]['value'] === 'Hello world'
```

Sensitive fields (passwords, etc.) are stripped by `SensitiveFieldRedactor`
before the JSON is stored, so the documents are safe to expose to
read-only consumers (the headless API submodule, downstream sync to
Neo4j/ArangoDB, third-party adapters).

On existing sites, run `drush updb` to add the column
(`content_graph_update_10002`), then `drush content-graph:rebuild` to
backfill it for rows that haven't changed since the update.

### Providers

Per-entity-type support is plugin-based. Each provider answers three
questions for one entity type:

- `supports()` — does this provider handle this entity?
- `normalize()` — scalar payload contributed to the content hash
- `discoverEdges()` — outgoing references this entity declares

The main module ships providers for every building-block entity type
so a fresh install can package and import content without enabling
anything else. Submodules exist only for specialized domain field
types that bring their own module dependencies or layered behavior.

**Built-in providers (main module):**

| Plugin ID         | Entity type     | Notes |
|-------------------|-----------------|-------|
| `default_entity`  | (catch-all)     | Fallback for any unclaimed content entity, priority `-100`. |
| `file_asset`      | `file`          | Asset byte handling via the package builder. |
| `user`            | `user`          | Strips passwords/roles/login data; lands as blocked stub on import. |
| `media`           | `media`         | Dormant when core media isn't installed. |
| `taxonomy`        | `taxonomy_term` | Dormant when core taxonomy isn't installed. |

**Opt-in submodules:**

| Submodule                       | Plugin ID         | Notes |
|---------------------------------|-------------------|-------|
| `content_graph_layout_builder`  | `layout_builder`  | Indexes inline blocks + `block_content` references inside `layout_section` fields. Ships a matching field rehydrator — see below. |

Future opt-in submodules planned for the same pattern: Paragraphs,
Canvas, Menu Link Content, Redirect, Pathauto, Commerce.

To add support for a new entity type, create a plugin class with the
`#[ContentGraphProvider]` attribute and either implement
`ContentGraphProviderInterface` directly or extend `DefaultEntityProvider`.
Bundle it inside an opt-in submodule when the entity type comes from
an outside contrib module; ship it inside the main module only for
core building blocks.

### What is captured

`DefaultEntityProvider::discoverEdges()` recognizes these field types:

- `entity_reference`, `entity_reference_revisions`
- `file`, `image`
- `link` (only when `uri` starts with `entity:` — http/mailto/internal links
  are not graph dependencies)

Edges targeting **config entity types** (user roles, vocabularies, view
modes, etc.) are intentionally dropped at insert time in
`GraphIndexer::indexEntity()` — they belong to config deployment, not
content packaging.

`GraphLiveIndexer::walk()` follows whatever edges the matched provider
returns from `discoverEdges()`. New field types (layout_section,
eventually paragraphs, canvas) get indexed at preview time automatically
as soon as their provider plugin is registered — no changes to the live
indexer or queue worker are required.

### Field rehydrators (import side)

Providers handle the export side: traversal, normalization, and
package serialization. The import side has a symmetric extension point
keyed by **field type** rather than entity type: a single
`layout_section` rehydrator handles layouts on nodes, media, or any
custom entity, and a future paragraphs rehydrator will handle
`entity_reference_revisions` everywhere it appears.

```php
interface FieldRehydratorInterface {
  public function supportsFieldType(string $fieldType): bool;
  /** @return array{values: array, warnings: list<string>} */
  public function rehydrate(string $fieldName, array $packagedValues): array;
}
```

Register tagged services with `content_graph.field_rehydrator`. The
`EntityApplier` consults the `FieldRehydratorRegistry` before falling
through to the generic reference/scalar logic, so each rehydrator only
sees the field types it claims.

The Layout Builder submodule ships `LayoutSectionRehydrator` as the
reference implementation. It walks packaged sections back into
`Section` + `SectionComponent` value objects, resolves inline-block
`block_uuid` → local `block_id`/`block_revision_id` via the
`EntityMatcher`, and degrades gracefully on missing or unknown block
plugin ids.

## Commands

All commands live under the `content-graph:` namespace. Aliases in
parentheses.

| Command                       | Alias    | Purpose |
|-------------------------------|----------|---------|
| `content-graph:rebuild`       | `cgr`    | Reindex by entity type. Auto-discovers supported types when `--entity-types` is omitted. Scoped clear by default; pass `--truncate` for a full wipe. |
| `content-graph:index`         | `cgi`    | Index one entity by UUID or local ID. |
| `content-graph:backfill`      | `cgbf`   | Force-index every entity of one type, bypassing auto-discovery. |
| `content-graph:dependencies`  | `cgd`    | Print the dependency closure for one entity. |
| `content-graph:export-preview`| `cgep`   | Deterministic JSON preview payload for one entity. |
| `content-graph:package-preview`| `cgpp`  | Dry-run a promotion package build. Prints manifest + report as JSON, writes nothing. |
| `content-graph:export-package`| `cgxp`   | Build and write a promotion package zip. Requires `--output=/path/to/package.zip` (or `--chunk-size` with `--output-dir`). Pass `--all` for the whole graph, `--entity-types=node,media` for typed bulk, `--chunk-size=5000 --output-dir=/path/` for chunked output. `--include-private` ships private:// file bytes; `--no-progress` suppresses the progress bar in scripted runs. |
| `content-graph:import-plan`   | `cgip`   | Dry-run an import: validate, preflight, plan per-entity actions. `--format=json` for machine output. Exits 0 when the plan is apply-safe, 1 otherwise. Read-only. |
| `content-graph:import-apply`  | `cgia`   | Apply a package on this site. Refuses unless the plan is apply-safe. `--dry-run` runs the planner only (equivalent to cgip). `--no-progress` suppresses the bar. |
| `content-graph:import-run`    | `cgir`   | Drain the async import queue and print a per-job table: status, what each job applied, and the failure reason for anything that failed. Exits non-zero if any job failed. Core's `queue:run content_graph_import` also works but reports only a count. |
| `content-graph:jobs`          | `cgj`    | List recent async import jobs with status and failure kind. `--status=failed` to filter, `--limit=N` to widen. |
| `content-graph:job-status`    | —        | Poll one job by uuid, locally or against a remote with `--remote=`. |
| `content-graph:job-cancel`    | —        | Cancel a queued job by uuid. |
| `content-graph:providers`     | `cgp`    | List registered provider plugins. |
| `content-graph:debug`         | `cgdbg`  | Show provider registry + supports() probe per entity type + current row counts. The fastest way to triage missing dependencies. |

### Promotion packages

`export-package` produces a zip suitable for moving content between
environments. The archive contains:

```
manifest.json                # source site, counts, requires
graph.json                   # closure: entities, edges, missing, cycles
entities/{type}/{uuid}.json  # per-entity payloads
assets/sha256/{hash}         # content-addressed file bytes
checksums.json               # sha256 over every other file
```

Root selectors are passed as `entity_type:uuid` pairs, comma-separated:

```bash
# Explicit roots + closure walk
drush cgxp "node:abc,node:def" --output=/tmp/promotion.zip

# Bulk modes (bypass traversal, stream directly from the projection)
drush cgxp --all --output=/tmp/full-graph.zip
drush cgxp --entity-types=node,media --output=/tmp/scoped.zip

# Chunked output (recommended for large bulk exports)
drush cgxp --all --chunk-size=5000 --output-dir=/tmp/packages/
```

Chunked output writes `pkg-0001.zip`, `pkg-0002.zip`, ... Each chunk is
independently importable; a failure on chunk N only requires rerunning N,
not the whole export. The writer refuses to overwrite existing chunks, so
clean the output directory between runs.

User entities ship as **stripped stubs**: only `uuid`, `name`, `mail`,
`preferred_langcode`, `preferred_admin_langcode`, and `timezone` cross
the wire. Password hashes, roles, init mail, and login/access timestamps
are deliberately omitted. Importers should land stub users blocked until
an administrator activates them.

### Importing a package

```bash
# Dry-run on the target: validate, preflight, per-entity plan
drush cgip /tmp/promotion.zip

# Apply for real (refuses unless the plan is apply-safe)
drush cgia /tmp/promotion.zip
```

The importer:

- Validates package integrity (schema, paths, sizes, checksums).
- Preflights structural requires against the target (modules, bundles,
  fields). Aborts upfront on missing surfaces with typed findings.
- Plans every entity as `create`, `create_revision`, `skip_identical`,
  or `conflict` (target changed independently since the last recorded
  import — tracked in `content_graph_import_log`).
- Topologically applies entities so prerequisites land before
  dependents; references resolve cleanly.
- Records every successful apply in the import log so the next planner
  run can detect divergence.

User entities ship as stripped stubs; the applier lands them blocked
so an administrator must activate them.

### Pushing a package to a remote site

```bash
# Build locally
drush cgxp --all --output=/tmp/promotion.zip

# Push to a remote target site (or apply locally without --remote)
CONTENT_GRAPH_REMOTE_PASSWORD=... \
  drush cgia /tmp/promotion.zip \
    --remote=https://staging.example.com \
    --user=importer-bot
```

The remote site must have the `content_graph_remote` submodule enabled
(`drush en content_graph_remote`). That submodule:

- Exposes `POST /content-graph/import` (multipart upload, form field
  `package`).
- Authenticates via `basic_auth` (HTTPS recommended) or session cookie.
- Requires the `apply content graph imports` permission. Granted only to
  trusted service accounts: a holder can write any content the package
  contains.
- Caps upload size at the PHP / web-server limits. For multi-GB
  packages, raise `upload_max_filesize` and `post_max_size` on the
  receiver, or ship chunked output via `cgxp --chunk-size=`.

Pass `--no-rollback` to ask the remote to leave partial-apply state in
place (useful for debugging). Defaults to roll back on the remote, just
like local apply.

### Asset bytes

File entity bytes ship inside the package at `assets/sha256/{hash}` and
are correlated to File entity UUIDs via `assets.json`. The importer
extracts them through three safety nets:

1. **Content-addressed dedup at apply time.** If the target uri already
   holds bytes whose SHA-256 matches the packaged hash, no write
   happens. Identical re-imports never touch disk.
2. **Post-extract hash verification.** Bytes are streamed to a sibling
   temp file, re-hashed, and atomically renamed onto the destination
   only when the digest matches. Truncated streams and tampered packages
   fail closed.
3. **Scheme availability check.** Packaged `private://` uris fail loudly
   on a target with no private wrapper rather than landing in an
   unexpected scheme.

The applier wraps the entire closure in a database transaction.
A failure mid-apply automatically rolls back every entity write
**and** restores any asset bytes touched up to that point — partial
state is never persisted. Pass `--no-rollback` to keep partial state
when debugging.

### Deletions

Deletions promote as state, not as an event, by depending on the
[Trash](https://www.drupal.org/project/trash) module. Trash implements soft
deletion as a `deleted` timestamp base field and leaves the entity in place,
so a deleted entity is still there to be traversed, packaged and applied.
The timestamp travels as an ordinary field value on the ordinary
create/update path — there is no tombstone format, no deletion manifest and
no destructive apply path.

That also bounds the blast radius of every bug in this area, including the
ones not yet found. A mistake in the packager, planner or applier leaves
content recoverable from a UI rather than gone.

Trash is a hard dependency of `content_graph_remote` and
`content_graph_staging`, not of `content_graph` itself. The projection,
packaging and query surfaces work fine on a site that never deletes
anything, and forcing a contrib dependency on every consumer to serve
promotion is the wrong trade. Requiring it on the promotion modules gets the
property that matters: no site can install promotion and then silently
ignore incoming deletions.

#### Sending a deletion

Deleted content vanishes from the lists an editor normally selects from, so
it is dispatched from the trash listing at `/admin/content/trash`. Tick the
rows, choose a destination from the bulk operations dropdown, and it ships
as an ordinary package.

Choosing that action does not send anything on its own — it takes you to a
form that asks which destination, and lets you add a note. The same form
serves `/admin/content`, so promoting live content and promoting a deletion
are the same three steps.

Destinations appear on that form in the order they are listed on
`/admin/config/services/content-graph/destinations`, which is drag-sortable.
Worth ordering deliberately: the first option is the one chosen by accident.

The action itself is created for you, one per entity type that is both
trash-enabled and indexed by content_graph. A type Trash manages but the
graph excludes — path aliases, typically — gets none, because there would be
nothing to package.

Nothing is dispatched automatically. A deletion reaches another environment
because somebody selected it, the same as every other promotion.

**Operators need `view deleted entities` as well as `access trash`.** The
first puts them on the listing; the second is what actually lets them send
from it. Trash forbids `view` on a trashed entity without it, and both the
action and the dispatcher enforce `view` on every root — so an operator
holding only `access trash` sees the rows but is not offered the send
action. Granting `access trash` alone looks like the feature is broken.

Four things to know when running this:

- **Both ends must enable Trash for the same entity types.**
  `trash.settings` `enabled_entity_types` decides which types get the
  `deleted` field. A source with nodes enabled pushing to a target without
  produces a package carrying a field the target cannot store, and the
  import is blocked at preflight with a `missing_field` finding naming the
  remedy.
- **Restoring propagates too.** A restore clears the timestamp, and the
  applier reads its absence as a restore rather than as "leave alone",
  handing the work to Trash so its own restore handlers run.
- **A deletion for content the target never had does nothing.** It is
  reported as `skip_absent_deletion` rather than applied. The alternative is
  creating the entity in order to delete it, which leaves the target holding
  something it never had, in a bin nobody filled, restorable into existence
  on a site where it never existed.
- **Purging does not propagate, by design.** Emptying the trash fires a real
  `entity_delete`, and that is the hard deletion this design exists to
  avoid pushing between environments. Drupal has no referential integrity on
  entity references: deleting a node, media item, file, user or block leaves
  every reference to it dangling with no error raised anywhere, and the
  source can only see the referrers its own graph knows about. A target
  routinely holds content the source has never seen. So purge stays a
  deliberate per-environment admin action, taken by someone looking at that
  environment.

The projection records the two states separately.
`content_graph_entity.deleted` is a tombstone, meaning hard-deleted and no
longer traversable or packageable; `trashed` means the entity is in the bin
and still both. Closure results report both.

## Admin UI

Three browser equivalents to the Drush surface, behind their own
permissions:

- **`/admin/content/content-graph/promote`** — three selection modes
  (pick roots / by entity type / whole graph), preview plan, build &
  download package. Requires `export content graph packages`.
- **`/admin/content/content-graph/import`** — upload a package zip,
  preview the plan, apply when apply-safe. Requires `apply content
  graph imports` (the same permission the HTTP receiver and Drush
  cgia use).
- **`/admin/content/content-graph/import-log`** — every import this site
  has received, with status tabs, what each one wrote, and the failure
  reason when one failed. Click a job for its per-entity outcome: which
  entities were created, which were skipped and why. That last part is the
  answer to "the import completed but nothing appeared", which is usually
  a package whose every root was skipped — `skip_absent_deletion` on a
  deletion for content this site never held, most often.

  Read-only: retrying means re-sending from the source, since the package
  belongs to the source and the local copy is swept on its own schedule.

### Keeping the import history

`content_graph.async` `job_retention_seconds` deletes terminal job rows
after 30 days by default. **Set it to `0` to keep them permanently** — the
history of what arrived, when, from whom, and why it failed is an audit
trail, and rows are cheap.

Package zips are swept on the 30-day window either way. They are the bulk
on disk, and a month-old package is rarely what anyone wants when reading
a failure reason.

For heavy exports or imports (thousands of entities), prefer Drush —
the UI runs in one HTTP request and is bounded by the PHP execution
time limit.

## Headless API (content_graph_api submodule)

Optional submodule exposing the graph to Next.js, mobile apps, and
AI/RAG consumers. Enable on the site you want to query, then use:

```bash
# Closure of a root, access-filtered to what the caller can view
curl -sS -u alice:secret -H 'Content-Type: application/json' \
  -d '{"roots":[{"entity_type":"node","uuid":"…"}]}' \
  https://site.example/api/content-graph/closure

# Immediate neighbors of one entity
curl -sS -u alice:secret \
  https://site.example/api/content-graph/entity/node/{uuid}/relations
```

Per-entity access is enforced for every returned row; redacted rows
are dropped entirely (no `{hidden:true}` markers — that would leak
existence) and the response carries a `redacted_count`. ETag headers
use the visible-entity content_hashes so `If-None-Match` enables
cheap revalidation for Next.js ISR or CDN caching.

Two permissions:

- **`access content graph api`** — gates the endpoints; per-entity
  view access still filters each row.
- **`view all content graph entities`** — bypass per-entity access.
  Reserved for trusted service accounts (vector-DB indexers, search
  rebuilders) that need a full view of the projection. Provided by the
  main module, because the admin graph previews apply the same filter
  and honor the same bypass.

Future commits will add server-side response caching keyed on role
hash + graph revision, CDN Surrogate-Key emission for tag-based
purges, and a `/changed` feed for incremental sync. See
`.plan/content-graph-headless-api.md` for the full design.

## Per-entity preview

Per-entity preview pages add a "Content graph" tab on supported entities:

- `/node/{node}/content-graph`
- `/media/{media}/content-graph`
- `/user/{user}/content-graph`
- `/taxonomy/term/{taxonomy_term}/content-graph`
- `/file/{file}/content-graph`

The preview page renders a small HTML shell; the closure JSON is fetched
asynchronously (`GET /admin/content/content-graph/closure/{entity_type}/{uuid}/graph.json`)
so the page itself stays tiny and the browser can revalidate via ETag.

Rendering uses Cytoscape (or an SVG fallback when cytoscape.js is
unavailable). The graph renderer applies three optimizations for large
closures:

- **Depth-bounded initial render.** Only the root + 1 hop draws on
  first paint. Nodes with hidden downstream neighbors carry a
  `(+N)` label and a doubled border; the JSON panel grows an "Expand
  connections" button that reveals the next hop in place, and a
  matching "Collapse connections" button when the node is expanded.
  Adjacency is **directed (outgoing only)** so expanding a hub
  entity (e.g. an author referenced by every page on the site)
  surfaces only its outgoing dependencies — not everything that
  points at it.
- **Persistent layout cache.** Computed node positions are stored in
  `content_graph_layout_cache` keyed by the closure's content_hash
  digest. On a cache hit the renderer uses cytoscape's `preset`
  layout and skips the force-directed pass entirely. Any entity
  mutation invalidates the cache for free because the hash changes.
- **Lazy JSON panel.** Clicking a node fetches its JSON from
  `/admin/content/content-graph/entity/{entity_type}/{uuid}/json`.
  An `AbortController` cancels in-flight requests when the user
  clicks a different node, so a slow earlier fetch can never
  overwrite a later click's panel.

Inline (non-reusable) `block_content` entities deliberately have
no "View graph from here" link — Drupal core's access handler
denies view access on their canonical route, so following would
land on a 403. The panel hides the affordance instead.

A bulk preview form lives at `/admin/content/content-graph` for selecting
arbitrary roots.

## Live indexer vs queue worker

Two paths write into the projection:

1. **Queue worker** (`content_graph_index`) — entity lifecycle hooks queue
   one item per upsert/delete. Runs on cron (60s/run). This is the steady
   state.
2. **Live indexer** (`GraphLiveIndexer::indexDependencyClosure`) — the
   preview controller walks the live entity graph and indexes every
   supported reference it encounters before reading the projection. This
   self-heals stale or missing rows so previews stay accurate without
   waiting on cron.

Both code paths share `GraphIndexer::indexKnownRevisions()`. Non-revisionable
entity types (file, user) are short-circuited to a single
`indexEntity()` call so they don't get dropped during revision walking.

## Error handling

Both `cgr` and the queue worker catch `\Throwable` per entity, log to the
`content_graph` channel, and continue. One bad entity will not stall a
rebuild or wedge the queue. See logs at `/admin/reports/dblog?type=content_graph`.

## Tests

```
vendor/bin/phpunit -c docroot/core/phpunit.xml.dist \
  docroot/modules/custom/content_graph/tests/src/Kernel
```

Kernel coverage (selection — full list under `tests/src/Kernel/`):

- `ContentGraphEndToEndTest` — full lifecycle: index → edges → traversal →
  revision-aware closure → delete → preview determinism
- `ContentGraphLiveIndexerTest` — preview-time recursive indexing via
  provider edges
- `ContentGraphQueueWorkerTest` — entity hook → queue → worker → projection
- `Import/EntityApplierTest` — create / create_revision / skip_identical
- `Import/ImportApplierTest` — full apply pipeline, revision-on-existing
  target, idempotent reapply
- `Import/ImportRollbackTest` — automatic rollback on partial failure
- Submodule kernel suites under
  `modules/content_graph_layout_builder/tests/` cover the LB provider
  + rehydrator + full round-trip (export → wipe → import → assert layout).

## Roadmap

Designs for the next slices of work live in `.plan/` at the project
root:

- `content-graph-async-import.md` — async + queue-based remote imports
  with status polling. Motivates the "Send to Staging" Views bulk
  action; introduces a typed-message + dispatcher/consumer glue layer
  for eventual Symfony Messenger migration.
- `content-graph-neo4j-sync.md` — `content_graph_neo4j` submodule that
  mirrors the projection to Neo4j via the `laudis/neo4j-php-client`
  PHP client (not a Drupal database driver). Unlocks Cypher analytics
  and a cross-CMS migration bridge.
- `content-graph-headless-api.md` — server-side response caching,
  CDN Surrogate-Key emission, and a `/changed` feed for the headless
  API submodule.

Upcoming provider work (not yet planned, follow the LB pattern):
Paragraphs, Canvas, Menu Link Content, Redirect, Pathauto, Commerce.
