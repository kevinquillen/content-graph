# Content Graph: ArangoDB

Mirrors the `content_graph` projection **plus the actual entity JSON
payloads** into ArangoDB. Distinct from the Neo4j submodule (which
only mirrors graph metadata) — ArangoDB stores full entity content
alongside the graph, making it a true headless replica that
downstream consumers can read without going back to Drupal.

This is the differentiator: ArangoDB is multi-model (documents +
graph + key/value + geo + full-text search via ArangoSearch in one
engine). Same query can join document filters with graph traversal.

## What it provides

- **`cg_entities`** — vertex collection. One document per entity,
  keyed by `entityType:uuid`. Carries the normalized field payload
  (`fields` block, same shape as the export package format).
- **`cg_files`** — vertex collection. File asset metadata (URI,
  sha256, bytes, mime).
- **`cg_references`** — edge collection. Graph edges with `_from`,
  `_to`, plus `fieldName`, `edgeKind`, `delta`, revision ids.
- **`content_graph`** — named graph definition linking the
  collections so AQL traversal queries can use
  `FOR v IN 1..N OUTBOUND … GRAPH 'content_graph'`.

## Setup

### 1. Install

```bash
composer require drupal/content_graph triagens/arangodb:^3.8
ddev drush en content_graph_arangodb
```

The submodule ships inside `drupal/content_graph`, which does not require
the client library itself, so sites that never mirror the graph do not
install it. Require it alongside, as above.

### 2. Configure the connection in `settings.php`

```php
$settings['content_graph_arangodb'] = [
  'endpoint' => 'tcp://arangodb:8529',
  'username' => 'content_graph',
  'password' => getenv('ARANGODB_PASSWORD'),
  'database' => 'content_graph',
  'timeout' => 30,
];
```

`endpoint` accepts the standard triagens URI forms — `tcp://host:port`,
`ssl://host:port`, `unix://socket`.

For local dev with the official ArangoDB image:

```bash
docker run --rm -p 8529:8529 \
  -e ARANGO_ROOT_PASSWORD=devpassword \
  arangodb:3
```

The first request needs to create the target database; if your
configured user doesn't have rights to create databases, do it once
via the web UI at `http://localhost:8529` or `arangosh`.

### 3. Verify the connection

```bash
drush content-graph:arangodb-status   # alias: cga-st
```

Reports connection ok plus current document/edge counts. Fails loud
with a useful message if `$settings` is missing or the server is
unreachable.

### 4. Reconcile existing content

```bash
drush content-graph:arangodb-sync     # alias: cga-s
```

Walks `content_graph_entity`, loads each entity, runs it through the
redact+normalize pipeline, and writes both the entity document AND
the outgoing edges to ArangoDB. Idempotent — safe to re-run.

## Sync modes

Same three modes as the Neo4j submodule. Configurable in
`content_graph_arangodb.settings` via the admin form at
`/admin/config/services/content-graph-arangodb` or via `drush cset`:

- **`queued`** (default) — hooks enqueue jobs; Drupal's queue runner
  processes asynchronously.
- **`incremental`** — sync runs inline on save/delete.
- **`disabled`** — no-op hooks; reconcile manually.

Production: use `queued` and run the queue worker frequently.

```cron
# every minute
APP=/var/www/html
* * * * * cd $APP && ./vendor/bin/drush queue:run content_graph_arangodb_sync
```

## What the document body looks like

```json
{
  "_key": "node:0b6af32e-1234-…",
  "entityType": "node",
  "uuid": "0b6af32e-1234-…",
  "drupalId": "42",
  "bundle": "article",
  "label": "Hello world",
  "langcode": "en",
  "contentHash": "f4c1…",
  "deleted": false,
  "fields": {
    "title": "Hello world",
    "field_body": [{"value": "…"}],
    "field_tags": [{"target_uuid": "…"}],
    "field_image": [{"target_uuid": "…"}]
  }
}
```

Reference fields keep their `target_uuid` shape (same as the export
package format) so consumers that want to follow them go through
the graph edges; the `fields` block is for content rendering.

Sensitive fields (passwords on user entities, etc.) are stripped
by the same `SensitiveFieldRedactor` the package builder uses, so
documents are safe to expose to read-only consumers.

## Sample AQL queries

### Orphans

```aql
FOR e IN cg_entities
  LET inbound = LENGTH(
    FOR v IN 1..1 INBOUND e cg_references RETURN 1
  )
  FILTER inbound == 0
  RETURN { entityType: e.entityType, uuid: e.uuid, label: e.label }
```

### Hub pages

```aql
FOR e IN cg_entities
  LET refs = LENGTH(FOR v IN 1..1 INBOUND e cg_references RETURN 1)
  SORT refs DESC
  LIMIT 20
  RETURN { entityType: e.entityType, label: e.label, refs }
```

### Deep dependency chain from a root

```aql
FOR v, e, p IN 1..10 OUTBOUND 'cg_entities/node:0b6af32e-…'
                              GRAPH 'content_graph'
  COLLECT depth = LENGTH(p.edges) WITH COUNT INTO entities
  RETURN { depth, entities }
```

### File usage — which content references which assets

```aql
FOR content IN cg_entities
  FOR f IN 1..1 OUTBOUND content cg_references
    FILTER IS_SAME_COLLECTION(cg_files, f)
    COLLECT file = f WITH COUNT INTO used_by
    SORT used_by DESC, file.bytes DESC
    LIMIT 50
    RETURN { uri: file.uri, bytes: file.bytes, used_by }
```

### Full-text search (requires an ArangoSearch view — see below)

```aql
FOR doc IN cg_entities_view
  SEARCH ANALYZER(
    doc.fields.field_body[*].value IN TOKENS(@query, 'text_en'),
    'text_en'
  )
  SORT BM25(doc) DESC
  LIMIT 25
  RETURN { uuid: doc.uuid, label: doc.label, score: BM25(doc) }
```

This is the multi-model payoff: structured graph traversal and
content search in the same database with the same query language.
Neo4j can't natively express this.

## ArangoSearch view setup

The submodule creates collections + the named graph, but NOT
ArangoSearch views — those need domain-specific field weighting and
analyzer choices that vary per site. Create one via `arangosh` or
the web UI:

```javascript
db._createView('cg_entities_view', 'arangosearch', {
  links: {
    cg_entities: {
      fields: {
        label: { analyzers: ['text_en'] },
        fields: {
          fields: {
            field_body: {
              fields: { value: { analyzers: ['text_en'] } }
            }
          }
        }
      },
      includeAllFields: false,
      storeValues: 'id'
    }
  }
});
```

## Drush commands

| Command                            | Alias    | Purpose |
|------------------------------------|----------|---------|
| `content-graph:arangodb-status`    | `cga-st` | Connection + collection counts. Smoke test after install. |
| `content-graph:arangodb-sync`      | `cga-s`  | Bulk reconcile. `--entity-types=node,paragraph` to scope. |
| `content-graph:arangodb-rebuild`   | `cga-r`  | Purges module-owned collections and re-syncs. |
| `content-graph:arangodb-query`     | `cga-q`  | Run an AQL query and table-print the result. |

## Coexists with the Neo4j submodule

Enable both. Each runs its own queue worker and writes to its own
backend. Sites can use Neo4j for graph analytics (Graph Data Science
library) AND ArangoDB for headless content delivery + full-text
search simultaneously. The two modules don't share state.

## Tests

```bash
ddev exec ./vendor/bin/phpunit -c docroot/core/phpunit.xml.dist \
  docroot/modules/custom/content_graph/modules/content_graph_arangodb/tests
```

Unit suite (17 tests, 47 assertions, no real ArangoDB required):

- `ArangoDbSyncTest` — every AQL statement the sync issues is
  captured (via a spying subclass override of `execute()`) and
  asserted: entity document UPSERT shape including the `fields`
  payload, edge replacement, file-asset upserts, deletes scoping
  to the right collections, file-target edges crossing to
  `cg_files`, bulk reconcile counts.
- `ArangoDbClientFactoryTest` — `$settings` validation paths.
- `ArangoDbSyncQueueWorkerTest` — routing + exception isolation.

Kernel coverage against a live ArangoDB is opt-in (set
`CONTENT_GRAPH_ARANGODB_TEST_URI`); the unit suite locks the AQL
contract without server dependency.

## Operational notes

- **Connection failure ≠ Drupal failure.** Save/delete hooks log
  ArangoDB errors and continue. Bulk reconcile fixes drift.
- **Storage footprint is larger than Neo4j's.** Because documents
  carry the full field payload, ArangoDB will be roughly the
  size of your content (compressed). Plan accordingly.
- **`triagens/arangodb` maintenance posture.** The official PHP
  client is less actively maintained than laudis/neo4j-php-client.
  Pinned to ^3.8 here. If the client ever falls behind ArangoDB
  protocol changes, the connector will need an update; the AQL
  schema itself remains stable.
- **Sync is one-way.** ArangoDB → Drupal writeback is out of scope.
  If ArangoDB drifts from SQL via manual edits, run
  `content-graph:arangodb-rebuild`.
