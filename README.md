# Content Graph

A sidecar graph projection of Drupal content entities. Drupal stays the
source of truth; the projection records every content entity and the
references between them, so you can ask what a piece of content depends
on, package that closure, and promote it to another environment.

On top of the projection the module provides:

- **Dependency discovery**: the full closure of any entity, through
  references, media, files, rich text embeds, links, Layout Builder,
  Paragraphs, Canvas and Site Studio.
- **Promotion packages**: a zip of a closure that another site can
  validate, plan and apply, through Drush or the admin UI, or pushed to a
  remote site (experimental).
- **Deletion promotion** through the [Trash](https://www.drupal.org/project/trash)
  module, as recoverable state rather than destructive deletes.
- **A page-builder inventory** of Layout Builder, Paragraphs, Site Studio
  and Canvas usage.
- **A headless API** over the graph, filtered by the caller's access
  (experimental).
- **Mirrors** of the graph to Neo4j or ArangoDB.

## Experimental parts

Remote pushing (`content_graph_remote` and `content_graph_staging`) and the
headless API (`content_graph_api`) are **experimental**. Their routes,
configuration, permissions and stored data may change between releases
without an upgrade path, and some of their documented settings are not yet
enforced; see [Pushing a package to a remote site](#pushing-a-package-to-a-remote-site).
Treat them as previews, and do not expose them to untrusted networks or
accounts.

This covers the async import pipeline they share, and the commands that
drive it: `content-graph:import-apply --remote`, `import-run`, `jobs`,
`job-status`, `job-cancel`, `dispatch` and `dispatch-log`.

The rest of the module is the stable core: the projection, dependency
discovery, packaging, local import, the inventory and the integrations
for Layout Builder, Paragraphs, Canvas and Site Studio.

## Requirements

- Drupal `^11.2 || ^12`.
- The main module needs nothing beyond core (and `node`). Each submodule
  declares what it needs; see [Modules](#modules).

## Installation

```bash
composer require drupal/content_graph
drush en content_graph
drush content-graph:rebuild
```

`content-graph:rebuild` indexes existing content. From then on, saves
keep the projection current through the `content_graph_index` queue,
which runs on cron.

The integrations are optional and listed under `suggest` in
`composer.json`. Require what you use before enabling its submodule, for
example:

```bash
composer require drupal/paragraphs
drush en content_graph_paragraphs

composer require laudis/neo4j-php-client:^3
drush en content_graph_neo4j
```

The Neo4j and ArangoDB submodules refuse to install without their client
library, and report it on the status page if it is removed later.

## Modules

| Module | Purpose | Requires |
|---|---|---|
| `content_graph` | The projection, traversal, packaging, import, inventory and admin UI. | core |
| `content_graph_layout_builder` | Inline blocks and block references inside Layout Builder layouts. | Layout Builder, Custom Block |
| `content_graph_paragraphs` | Paragraph references, export and rehydration, nested included. | Paragraphs, Entity Reference Revisions |
| `content_graph_canvas` | Drupal Canvas component trees and their inputs. | [Canvas](https://www.drupal.org/project/canvas) |
| `content_graph_site_studio` | Acquia Site Studio layout canvases and their parent pointers. | Site Studio (`acquia/cohesion`), Entity Reference Revisions |
| `content_graph_remote` | **Experimental.** Receives packages from another site over HTTP, with an import log. | Basic Auth, Trash `>=3.1` |
| `content_graph_staging` | **Experimental.** Sends packages to configured remote destinations. | Key, Trash `>=3.1`, Views Bulk Operations |
| `content_graph_bulk` | Builds a package from rows selected in a view. | Views Bulk Operations |
| `content_graph_api` | **Experimental.** Read-only JSON API over the graph. | Basic Auth |
| `content_graph_neo4j` | Mirrors the projection to Neo4j. | `laudis/neo4j-php-client` |
| `content_graph_arangodb` | Mirrors the projection and entity documents to ArangoDB. | `triagens/arangodb` |

Most submodules have their own README under `modules/` with setup and
operating detail.

## Architecture

```
Drupal entity storage
  ↓ entity insert / update / delete (OOP hooks)
ContentGraphManager → queue: content_graph_index
  ↓ ContentGraphQueueWorker
GraphIndexer
  ↓ writes to
content_graph_entity / content_graph_revision /
content_graph_edge / content_graph_asset
  ↑ reads from
GraphTraversal · package builder · inventory · Content Graph API · mirrors
```

The graph tables live on the default database, or on a separate
connection named `content_graph` if one is declared in `settings.php`
(see `GraphDatabase::connection()`). Everything that reads the projection
goes through that connection.

### Graph scope

`/admin/config/content-graph/settings` chooses which entity types and
bundles are indexed. Nothing is excluded by default. Excluding a type also
removes it from other entities' closures, so it stops travelling inside
their packages: right for derived data such as path aliases, a mistake for
anything an editor authors.

### Per-entity JSON document

`content_graph_entity` also stores each entity's normalized and redacted
payload in the `document` column. It has the same shape as the
[ArangoDB submodule](modules/content_graph_arangodb/README.md)'s
`cg_entities` document body, so parsing code that targets either backend
works against both:

```json
{
  "entityType": "node",
  "uuid": "0b6af32e-...",
  "drupalId": "42",
  "bundle": "article",
  "label": "Hello world",
  "langcode": "en",
  "contentHash": "f4c1...",
  "fields": {
    "title": { "type": "string", "values": [{ "value": "Hello world" }] },
    "field_body": { "type": "text_long", "values": [{ "value": "..." }] }
  }
}
```

It is a native JSON column: `json` on MySQL and SQLite, `jsonb` on
PostgreSQL (on MariaDB, `JSON` is `LONGTEXT` with a validity check). Reads
return the JSON as a string. MySQL and PostgreSQL normalize what they hand
back, reordering keys and whitespace, so compare decoded values, never the
raw text. NUL characters are stripped from field values before encoding,
because `jsonb` rejects them.

```php
$rows = \Drupal::service('content_graph.database')
  ->rows('content_graph_entity', ['entity_type' => 'node', 'uuid' => $uuid]);
$document = json_decode($rows[0]['document'] ?? '', TRUE);
// $document['fields']['title']['values'][0]['value'] === 'Hello world'
```

Sensitive fields (passwords and the like) are redacted by
`SensitiveFieldRedactor` before the document is stored. Field access is
not applied to the stored document, so anything serving it to users must
filter it; the API strips it and reads field values from the live entity
instead.

On existing sites, `drush updb` adds the column
(`content_graph_update_10002`) and converts it to the JSON type
(`content_graph_update_10007`). Run `drush content-graph:rebuild`
afterwards to backfill rows that have not changed since. If a database
refuses the conversion, the update recreates the column empty and says so;
the rebuild repopulates it.

### Providers

Support for an entity type is a plugin. Each provider answers, for the
entities it claims:

- `supports()`: does this provider handle this entity?
- `normalize()`: the payload contributed to the content hash.
- `discoverEdges()`: the outgoing references this entity declares.

| Plugin ID | Entity type | Module | Notes |
|---|---|---|---|
| `default_entity` | any content entity | main | Catch-all for anything no other provider claims. |
| `config_entity` | config entities | main | Stubs for config that content requires. Config itself deploys through config sync, not packages. |
| `file_asset` | `file` | main | Asset bytes travel with the package. |
| `user` | `user` | main | Packaged as a stub of `uuid` and `name` only; lands blocked on import. |
| `media` | `media` | main | Dormant without core Media. |
| `taxonomy` | `taxonomy_term` | main | Dormant without core Taxonomy. |
| `layout_builder` | any with a layout | `content_graph_layout_builder` | Inline blocks and block references in `layout_section` fields. |
| `paragraph` | `paragraph` | `content_graph_paragraphs` | |
| `canvas_page` | `canvas_page` | `content_graph_canvas` | Rewrites component input references to UUIDs and back. |
| `cohesion_layout` | `cohesion_layout` | `content_graph_site_studio` | References embedded in the layout canvas JSON. |

To support a new entity type, add a plugin with the
`#[ContentGraphProvider]` attribute that implements
`ContentGraphProviderInterface` or extends `DefaultEntityProvider`.
Subclasses of `DefaultEntityProvider` keep its constructor and take any
extra services in their own `create()`. Put providers for contrib entity
types in an opt-in submodule, so the main module never depends on them.

### What is captured

`DefaultEntityProvider::discoverEdges()` follows:

- `entity_reference` and `entity_reference_revisions` fields, and custom
  field types that extend them.
- `file` and `image` fields.
- `link` fields pointing at content, as `entity:node/12` or as an
  `internal:/node/12` path the router resolves. External, mailto and other
  non-entity links are not dependencies.
- Entities embedded in rich text (`text`, `text_long`,
  `text_with_summary`): any tag carrying both `data-entity-type` and
  `data-entity-uuid`, which covers `<drupal-media>`, `<drupal-entity>`,
  and the `<img>` and `<a>` tags CKEditor's file upload stamps.

Edges to config entity types (roles, vocabularies, view modes) are dropped
at index time; config belongs to config deployment, not content packaging.

### Field rehydrators (import side)

Providers handle export. Import has a matching extension point keyed by
field type rather than entity type, so one rehydrator handles that field
type wherever it appears:

```php
interface FieldRehydratorInterface {
  public function supportsFieldType(string $fieldType): bool;
  /** @return array{values: array, warnings: list<string>} */
  public function rehydrate(string $fieldName, array $packagedValues): array;
}
```

Register a service tagged `content_graph.field_rehydrator`. The
`EntityApplier` asks the `FieldRehydratorRegistry` before falling back to
the generic reference and scalar handling. The submodules ship:

- `LayoutSectionRehydrator` (Layout Builder): resolves inline block UUIDs
  back to local block and revision IDs.
- `EntityReferenceRevisionsRehydrator` (Paragraphs): nested paragraph
  trees, with parent pointers rebound.
- `ComponentTreeFieldRehydrator` (Canvas): component input references from
  UUIDs back to local IDs.
- `CohesionEntityReferenceRevisionsRehydrator` (Site Studio): layout parent
  pointers. Run `drush cohesion:rebuild` after an import so Site Studio
  regenerates styles and templates.

## Commands

All commands are under `content-graph:`.

| Command | Alias | Purpose |
|---|---|---|
| `content-graph:rebuild` | `cgr` | Reindex by entity type. Discovers supported types when `--entity-types` is omitted. Clears only the rebuilt types; `--truncate` wipes everything first. |
| `content-graph:index` | `cgi` | Index one entity by UUID or ID. `--closure` also indexes everything it references; `--current-only` limits that to current revisions. |
| `content-graph:backfill` | `cgbf` | Force-index every entity of one type, bypassing discovery. |
| `content-graph:dependencies` | `cgd` | Print the dependency closure of one entity. |
| `content-graph:export-preview` | `cgep` | Deterministic JSON preview of one entity's closure. |
| `content-graph:package-preview` | `cgpp` | Dry-run a package build and print its manifest and report. Writes nothing. |
| `content-graph:export-package` | `cgxp` | Build a package zip. See [Promotion packages](#promotion-packages). |
| `content-graph:import-plan` | `cgip` | Validate, preflight and plan an import. `--format=json` for machine output. Exits 0 when the plan is apply-safe. Read-only. |
| `content-graph:import-apply` | `cgia` | Apply a package here, or push it with `--remote` (experimental). Refuses unless the plan is apply-safe. |
| `content-graph:import-run` | `cgir` | Experimental. Drain the async import queue and print what each job did. Exits non-zero if any failed. |
| `content-graph:jobs` | `cgj` | Experimental. List recent async import jobs. `--status=failed` filters, `--limit=N` widens. |
| `content-graph:job-status` | `cgjs` | Experimental. Poll one job, locally or on a remote with `--remote=`. |
| `content-graph:job-cancel` | `cgjc` | Experimental. Cancel a queued job. |
| `content-graph:inventory` | `cginv` | Page-builder inventory. `--builder=` skips the prompt. |
| `content-graph:providers` | `cgp` | List registered providers. |
| `content-graph:debug` | `cgdbg` | Provider registry, a `supports()` probe per entity type, and row counts. The fastest way to triage a missing dependency. |
| `content-graph:dispatch` | `cgds` | (`content_graph_staging`) Experimental. Send entities to a configured destination. |
| `content-graph:dispatch-log` | `cgdl` | (`content_graph_staging`) Experimental. Recent dispatches. |
| `content-graph:neo4j-status`, `-sync`, `-rebuild`, `-query` | `cgn-st`, `cgn-s`, `cgn-r`, `cgn-q` | (`content_graph_neo4j`) Check, reconcile, rebuild and query the Neo4j mirror. |
| `content-graph:arangodb-status`, `-sync`, `-rebuild`, `-query` | `cga-st`, `cga-s`, `cga-r`, `cga-q` | (`content_graph_arangodb`) The same for ArangoDB. |

## Promotion packages

A package is a zip that moves content between environments:

```
manifest.json                # source site, counts, requires
graph.json                   # closure: entities, edges, missing, cycles
entities/{type}/{uuid}.json  # per-entity payloads
assets.json                  # file entity UUID to asset hash
assets/sha256/{hash}         # content-addressed file bytes
checksums.json               # sha256 of every other entry
```

Roots are `entity_type:uuid` pairs, comma-separated:

```bash
# Explicit roots plus their closure
drush cgxp "node:abc,node:def" --output=/tmp/promotion.zip

# Bulk modes stream straight from the projection
drush cgxp --all --output=/tmp/full-graph.zip
drush cgxp --entity-types=node,media --output=/tmp/scoped.zip

# Chunked output, recommended for large bulk exports
drush cgxp --all --chunk-size=5000 --output-dir=/tmp/packages/
```

Chunked output writes `pkg-0001.zip`, `pkg-0002.zip` and so on. Each chunk
imports on its own, so a failure on one only means rerunning that one. The
writer refuses to overwrite existing chunks, so clear the directory
between runs.

`private://` file bytes are left out unless asked for: `--include-private`
on Drush, or the "Include private:// file bytes" checkbox on the forms.

User entities travel as stubs of `uuid` and `name`. Email addresses,
password hashes, roles, language and timezone settings, and login
timestamps are never packaged, and the importer lands new stub users
blocked.

### Who may package what

The package builder walks the whole closure and serializes every stored
field, so the UI, the bulk action and staging dispatch check the operator
first and refuse the whole package if any of it is hidden from them:

- every entity in the closure, in every translation, must be viewable;
- every stored, non-empty field on it must be viewable;
- with private bytes included, every private file must pass
  `hook_file_download()` for the operator, as a download would.

Refusals name the visible content and field that led to the problem,
never the hidden content itself. Bulk builds check again when the batch
actually runs. User stubs are exempt, since they carry only a name.
`view all content graph entities` bypasses the check. Drush exports run
as a system task and are not checked.

### Importing a package

```bash
# Dry run: validate, preflight, plan each entity
drush cgip /tmp/promotion.zip

# Apply (refuses unless the plan is apply-safe)
drush cgia /tmp/promotion.zip
```

The importer:

- Validates the package: schema, paths, entry sizes, compression ratio
  and checksums.
- Preflights what the content needs on this site (modules, bundles,
  fields, and builder specifics such as Site Studio components and Canvas
  component versions) and stops early with typed findings.
- Plans each entity. Applicable statuses are `create`, `create_revision`,
  `skip_identical` and `skip_absent_deletion`. Blocking ones include
  `conflict` (changed here since the last import, tracked in
  `content_graph_import_log`), `id_collision`, `missing_bundle`,
  `missing_field`, `missing_dependency` and `asset_missing`.
- Applies in dependency order, so references resolve as they land, inside
  one transaction: a failure part way rolls back every entity write and
  any asset bytes. `--no-rollback` keeps partial state for debugging.
- Records each apply in the import log, so the next plan can detect
  divergence.

Writes go through the entity API (`create()`, `save()`, Trash's restore),
so hooks, revisions, caches and path aliases behave as for any save.

### Package limits

`content_graph.async` bounds what any imported package may contain,
whether uploaded, pushed or read from disk: `package_max_file_count`, `package_max_compression_ratio`,
`package_max_control_file_bytes` (manifest, graph, checksums and assets
index; 128 MiB) and `package_max_entity_file_bytes` (any one entity
payload; 32 MiB). Entries are refused on the bytes actually inflated, not
only the size the archive declares.

### Pushing a package to a remote site

This is experimental; see [Experimental parts](#experimental-parts).

The receiving site enables `content_graph_remote`, which exposes
`POST /content-graph/import` (synchronous) and
`POST /content-graph/import-async` (queued, with a status endpoint). Both
authenticate with Basic Auth and require `apply content graph imports`,
which should go only to a trusted service account: its holder can write
any content a package carries.

```bash
CONTENT_GRAPH_REMOTE_PASSWORD=... \
  drush cgia /tmp/promotion.zip \
    --remote=https://staging.example.com \
    --user=importer-bot \
    --async --wait
```

`--async` returns a job immediately and survives timeouts the
synchronous endpoint would not; `--wait` polls it to completion;
`--request-id` makes the push idempotent. Async jobs apply when the
receiver's `content_graph_import` queue runs. See the
[remote README](modules/content_graph_remote/README.md) for the worker,
replay protection and setup.

Not every `content_graph.async` setting the receiver ships with is
enforced yet. `max_package_bytes`, `operator_quota_pending`,
`operator_quota_disk_bytes`, `max_attempts` and `replay_window_seconds`
are installed but not read: there is no size cap or per-operator quota on
async uploads beyond PHP's and the web server's own upload limits, a job
is attempted at most 3 times, and the replay window is fixed at 10 minutes.

For editors, `content_graph_staging` (also experimental) sends the same
packages from the UI to configured destinations, with a dispatch log,
retries and remote cancellation. Destinations can be marked protected, so that only holders
of `dispatch to protected destinations` can send to, preview against or
cancel jobs on them. See the
[staging README](modules/content_graph_staging/README.md).

### Asset bytes

File bytes travel at `assets/sha256/{hash}`, matched to File entities
through `assets.json`. On import:

1. **Deduplicated by hash.** If the target URI already holds bytes with
   the same SHA-256, nothing is written, so identical re-imports never
   touch disk.
2. **Verified after extraction.** Bytes stream to a temporary sibling, are
   hashed again, and are renamed into place only if the hash matches.
   Truncated or tampered packages fail closed.
3. **Scheme checked.** A `private://` file fails loudly on a target with
   no private file system, rather than landing somewhere unexpected.

### Deletions

Deletions promote as state, not as an event, through the
[Trash](https://www.drupal.org/project/trash) module. Trash soft-deletes by
setting a `deleted` timestamp field and leaving the entity in place, so a
deleted entity can still be traversed, packaged and applied. The timestamp
travels as an ordinary field value on the ordinary create and update path:
there is no tombstone format, no deletion manifest and no destructive apply
path.

That also bounds the blast radius of every bug in this area, including the
ones not yet found. A mistake in the packager, planner or applier leaves
content recoverable from a UI rather than gone.

Trash is a dependency of `content_graph_remote` and
`content_graph_staging`, not of `content_graph`. The projection, packaging
and query features work on a site that never deletes anything, and forcing
a contrib dependency on every user to serve promotion is the wrong trade.
Requiring it on the promotion modules gets the property that matters: no
site can install promotion and then silently ignore incoming deletions.

#### Sending a deletion

Deleted content disappears from the lists an editor normally selects from,
so it is sent from the trash listing at `/admin/content/trash`. Tick the
rows, choose a destination from the bulk operations, and it ships as an
ordinary package.

Choosing that action does not send anything yet. It opens a form asking
which destination, with an optional note. The same form serves
`/admin/content`, so promoting live content and promoting a deletion are
the same three steps.

Destinations appear in the order listed at
`/admin/config/services/content-graph/destinations`, which is
drag-sortable. Order them deliberately: the first option is the one chosen
by accident.

The action is created for you, one per entity type that is both
trash-enabled and indexed. A type Trash manages but the graph excludes,
typically path aliases, gets none, because there would be nothing to
package.

Nothing is sent automatically. A deletion reaches another environment
because somebody selected it, the same as every other promotion.

**Operators need `view deleted entities` as well as `access trash`.** The
second puts them on the listing; the first is what lets them send from it.
Trash forbids `view` on a trashed entity without it, and the action and
dispatcher check `view` on every root, so an operator with only
`access trash` sees the rows but is not offered the send action.

Four things to know when running this:

- **Both ends must enable Trash for the same entity types.**
  `trash.settings` `enabled_entity_types` decides which types get the
  `deleted` field. A source with nodes enabled pushing to a target without
  produces a package carrying a field the target cannot store, and
  preflight blocks the import with a `missing_field` finding naming the
  fix.
- **Restoring propagates too.** A restore clears the timestamp, and the
  applier reads its absence as a restore rather than as "leave alone",
  handing the work to Trash so its restore handlers run.
- **A deletion for content the target never had does nothing.** It is
  reported as `skip_absent_deletion`. The alternative is creating the
  entity in order to delete it, which leaves the target holding something
  it never had, restorable into existence on a site where it never
  existed.
- **Purging does not propagate, by design.** Emptying the trash fires a
  real `entity_delete`, the hard deletion this design exists to avoid
  pushing between environments. Drupal has no referential integrity on
  entity references: deleting a node, media item, file, user or block
  leaves every reference to it dangling with no error, and the source can
  only see the referrers its own graph knows about. A target routinely
  holds content the source has never seen. So purging stays a deliberate
  admin action in each environment, taken by someone looking at it.

The projection records the two states separately.
`content_graph_entity.deleted` is a tombstone: hard-deleted, no longer
traversable or packageable. `trashed` means in the bin, and still both.

## Admin UI

| Page | Provided by | Permission |
|---|---|---|
| `/admin/config/content-graph` | main | any of the module's permissions; lists the pages below |
| `/admin/config/content-graph/settings`: graph scope | main | `administer content graph` |
| `/admin/content/content-graph/promote`: pick roots, preview the plan, build and download a package | main | `export content graph packages` |
| `/admin/content/content-graph/import`: upload a package, preview the plan, apply | main | `apply content graph imports` |
| `/admin/config/content-graph/uploads`: uploads not yet applied, with deletion | main | `apply content graph imports` |
| `/admin/config/content-graph/inventory`: page-builder inventory | main | `view content graph` |
| "Build a promotion package" bulk action on views | `content_graph_bulk` | `export content graph packages` |
| `/admin/content/content-graph/import-log`: every import received, per-entity outcomes, failure reasons | `content_graph_remote` | `apply content graph imports` |
| `/admin/config/services/content-graph/destinations`, the "Send to a remote destination" action, and the dispatch log at `/admin/content/content-graph/dispatches` | `content_graph_staging` | `send content graph to staging`, `administer content graph staging` |
| `/admin/config/services/content-graph-neo4j`, `/admin/config/services/content-graph-arangodb` | the mirrors | `administer content graph neo4j`, `administer content graph arangodb` |

The promote form picks content by type and name, or takes pasted
`entity_type:uuid` selectors. For thousands of entities prefer Drush or
the bulk action: the form builds in one request, bounded by PHP's
execution time limit. When a bulk or staging build fails, the operator
sees a generic message and the detail goes to the site log.

### Keeping the import history

`content_graph.async` `job_retention_seconds` deletes finished job rows
after 30 days by default. **Set it to `0` to keep them permanently.** The
record of what arrived, when, from whom, and why it failed is an audit
trail, and rows are cheap.

Package zips are swept on the 30-day window either way. They are the bulk
on disk, and a month-old package is rarely what anyone wants when reading
a failure reason.

## Page-builder inventory

`drush cginv` or `/admin/config/content-graph/inventory` reports page
builder usage from the projection:

- **Layout Builder**: bundles with Layout Builder enabled, and inline
  blocks by bundle.
- **Paragraphs**: paragraphs by type, and the host fields holding them.
- **Site Studio**: components by placement count, custom style and
  template references (from Site Studio's `coh_usage` index), and
  components never referenced.
- **Canvas**: components by placement count across every entity type with
  a component tree, components placed at more than one version, and
  configured components not placed in content.

Counts describe current content only. Deleted and trashed content is left
out, and paragraphs, inline blocks and Site Studio layouts count only when
a current revision of a live host uses them, so old revisions and
leftovers do not inflate them. Component placements are read from each
builder's stored structure.

Two limits: the Canvas "not placed" list cannot see components used only
in Patterns, page regions or content templates, and Site Studio and Canvas
counts come from each entity's most recently indexed revision, which may
be a draft under content moderation.

## Headless API

This is experimental; see [Experimental parts](#experimental-parts).

`content_graph_api` exposes the graph to front ends, apps and AI or
search pipelines:

```bash
# Closure of one or more roots, filtered to what the caller can view
curl -sS -u alice:secret -H 'Content-Type: application/json' \
  -d '{"roots":[{"entity_type":"node","uuid":"..."}],"depth":3,"fields":["title"]}' \
  https://site.example/api/content-graph/closure

# Incoming and outgoing references of one entity
curl -sS -u alice:secret \
  https://site.example/api/content-graph/entity/node/{uuid}/relations
```

- Every row is checked against the caller's entity access, and every
  reference against field access. Hidden rows are dropped entirely, not
  marked, so their existence does not leak, and the response carries a
  `redacted_count`.
- Field values are opt-in: `fields` names the ones to return, or
  `"include_fields": true` returns every readable one. They are read from
  the live entity and filtered by field access, never from the stored
  document.
- Requests are bounded by `content_graph_api.settings`: `max_roots`,
  `max_depth`, `max_entities` and `max_edges_per_direction`, 100, 20, 100
  and 100 by default. Exceeding one is an error, not a silent truncation.
- Responses carry an `ETag` covering the content and the caller's access
  contexts, so `If-None-Match` revalidates cheaply and two callers with
  different access never share a tag.

## Graph mirrors

`content_graph_neo4j` and `content_graph_arangodb` mirror the projection
into a graph database for analytics and traversal queries. Each needs its
client library from Composer and connection details in `settings.php`, and
reconciles with its `*-sync` command. Unconfigured, each falls back to a
client that does nothing. See the
[Neo4j](modules/content_graph_neo4j/README.md) and
[ArangoDB](modules/content_graph_arangodb/README.md) READMEs.

## Permissions

| Permission | Module | Restricted | Grants |
|---|---|---|---|
| `view content graph` | main | | The page-builder inventory. |
| `export content graph packages` | main | yes | Building packages in the UI, subject to the operator's own access. |
| `apply content graph imports` | main | yes | Importing packages, in the UI and over HTTP. Its holder can write any content a package carries. |
| `administer content graph` | main | yes | Graph scope settings. |
| `view all content graph entities` | main | yes | Bypasses entity and field access in the API and in package checks, including the private file check. For trusted service accounts. |
| `access content graph api` | `content_graph_api` | yes | The API endpoints; each row is still access-filtered. |
| `send content graph to staging` | `content_graph_staging` | | Sending to destinations, subject to the sender's own access. |
| `dispatch to protected destinations` | `content_graph_staging` | | Sending to, previewing against and cancelling jobs on protected destinations. |
| `administer content graph staging` | `content_graph_staging` | | Managing destinations. |
| `administer content graph neo4j`, `administer content graph arangodb` | the mirrors | yes | The mirror settings pages. |

## Live indexer and queue worker

Two paths write to the projection:

1. **The queue worker** (`content_graph_index`). Entity hooks queue one
   item per save or delete, processed on cron. This is the steady state.
2. **The live indexer** (`GraphLiveIndexer::indexDependencyClosure()`).
   `drush content-graph:index --closure` walks the live entity graph and
   indexes every supported reference it meets, repairing stale or missing
   rows without waiting for cron.

Both share `GraphIndexer::indexKnownRevisions()`. Non-revisionable entity
types such as files and users are indexed with a single `indexEntity()`
call so the revision walk does not drop them.

## Error handling

`cgr` and the queue worker catch `\Throwable` per entity, log it to the
`content_graph` channel, and carry on, so one bad entity does not stall a
rebuild or wedge the queue. Logs are at
`/admin/reports/dblog?type=content_graph`.

## Tests

Unit and kernel tests live under `tests/src/` and each submodule's
`tests/src/`. Installing the project with its `require-dev` dependencies
brings in what the submodule suites need (Paragraphs, Entity Reference
Revisions, Key, Trash, Views Bulk Operations and both graph clients). None
of the suites needs a running Neo4j or ArangoDB. From a Drupal site with
the module at `web/modules/contrib/content_graph`:

```bash
vendor/bin/phpunit -c web/core web/modules/contrib/content_graph
```

The drupal.org GitLab CI template runs PHPUnit, PHPCS (`Drupal` and
`DrupalPractice`) and PHPStan against Drupal 11, and against 12 when its
next-major jobs are enabled.

## Further reading

- `docs/decisions/`: architecture decision records, among them
  out-of-band asset transfer, the async pipeline's security posture,
  remote dispatch, deletions as Trash state, and field-level conflict
  resolution.
- `docs/follow-ups.md`: known gaps and planned work.
- `docs/working-on-this.md`: operational notes for maintainers.
