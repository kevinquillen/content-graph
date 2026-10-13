# Content Graph: Neo4j

Mirrors the `content_graph` projection (entities + edges + file assets)
into a Neo4j database so the graph is queryable via Cypher. One-way:
Drupal stays the source of truth; Neo4j is a derived view that the
module rebuilds on demand.

Enable when you want graph-native analytics (orphans, hub pages,
content clusters, broken-link clusters) or a Cypher-speaking
intermediate format for cross-CMS migration.

## What it is *not*

This is not a Drupal database driver. The submodule never touches
Drupal's Connection / Schema / query-builder APIs — it wraps
`laudis/neo4j-php-client` as a regular Drupal service, the same
pattern Drupal sites already use for Elasticsearch, Redis, and
Algolia. The full design rationale lives in
`.plan/content-graph-neo4j-sync.md`.

## Setup

### 1. Install

```bash
composer require drupal/content_graph laudis/neo4j-php-client:^3
ddev drush en content_graph_neo4j
```

The submodule ships inside `drupal/content_graph`, which does not require
the client library itself, so sites that never mirror the graph do not
install it. Require it alongside, as above.

### 2. Configure the connection in `settings.php`

Connection details live in `$settings`, **not** the `$databases`
array. Drupal's database abstraction is SQL-shaped and offers no
benefit over the Neo4j-native Bolt/HTTP client.

```php
$settings['content_graph_neo4j'] = [
  'uri' => 'bolt://neo4j.internal:7687',
  'username' => 'content_graph',
  'password' => getenv('NEO4J_PASSWORD'),
  'database' => 'neutral',
];
```

For local dev with the official Neo4j image:

```bash
docker run --rm -p 7474:7474 -p 7687:7687 \
  -e NEO4J_AUTH=neo4j/devpassword \
  -e NEO4J_PLUGINS='["graph-data-science"]' \
  neo4j:5
```

Then `$settings['content_graph_neo4j']['uri'] = 'bolt://localhost:7687'`
with `username=neo4j`, `password=devpassword`.

### 3. Verify the connection

```bash
drush content-graph:neo4j-status   # alias: cgn-st
```

Reports Neo4j connection status + node/edge counts. Fails loud with
a useful message if `$settings` is missing or the server is unreachable.

### 4. Reconcile existing content

```bash
drush content-graph:neo4j-sync     # alias: cgn-s
```

Walks `content_graph_entity` and upserts every row + outgoing edges
+ file assets into Neo4j. Idempotent — safe to re-run any time.

## Sync modes

Configurable in `content_graph_neo4j.settings` config:

- **`queued`** (default) — entity save/delete hooks enqueue a job to
  the `content_graph_neo4j_sync` queue; Drupal's queue runner processes
  asynchronously. Saves are cheap; Neo4j drift can lag by the
  runner cadence.
- **`incremental`** — sync runs inline on save/delete. Lowest latency,
  but the save request pays the Neo4j RTT and any sync error
  surfaces to the operator. Best for dev or small sites.
- **`disabled`** — hooks are no-ops; operators reconcile manually via
  `drush content-graph:neo4j-sync`. Useful for staged rollouts.

For production use `queued` and run the queue worker frequently:

```cron
# every minute
* * * * * /var/www/html/vendor/bin/drush queue:run content_graph_neo4j_sync
```

`entity_types` in config restricts which types the hooks act on. Empty
list = every type. Useful to skip noisy types (`path_alias`, etc.).

## Cypher schema

The module owns two node labels and two relationship types in Neo4j:

```cypher
(:Entity {entityType, uuid, drupalId?, bundle?, label?,
          langcode?, contentHash?, deleted})

(:File   {uuid, uri?, sha256?, bytes?, mimeType?})

(:Entity)-[:REFERENCES {fieldName, edgeKind, delta,
                        sourceRevisionId?, targetRevisionId?}]->(:Entity)

(:Entity)-[:STORES]->(:File)
```

Constraints (created idempotently on first sync):

```cypher
CREATE CONSTRAINT entity_uuid IF NOT EXISTS
  FOR (e:Entity) REQUIRE (e.entityType, e.uuid) IS UNIQUE;

CREATE CONSTRAINT file_uuid IF NOT EXISTS
  FOR (f:File) REQUIRE f.uuid IS UNIQUE;
```

All Drupal-created nodes carry the `:Entity` label (or `:File` for
file assets) so cleanup operations scope to "only what content_graph
manages" — coexisting safely with other graphs in the same Neo4j
database.

## Sample analytics queries

Run any of these via Neo4j Browser, `cypher-shell`, or
`drush content-graph:neo4j-query "..."`.

### Orphans — entities nothing references

```cypher
MATCH (n:Entity)
WHERE NOT (()-[:REFERENCES]->(n))
RETURN n.entityType, n.uuid, n.label
ORDER BY n.entityType, n.label;
```

### Hub pages — top 20 by inbound reference count

```cypher
MATCH (n:Entity)<-[r:REFERENCES]-()
RETURN n.entityType, n.uuid, n.label, count(r) AS refs
ORDER BY refs DESC
LIMIT 20;
```

### Deepest dependency chain from a specific root

```cypher
MATCH path = (root:Entity {entityType: 'node', uuid: $rootUuid})
            -[:REFERENCES*]->(leaf)
RETURN max(length(path)) AS deepest;
```

### Broken-link clusters — authors with content referencing missing entities

```cypher
MATCH (author:Entity {entityType: 'user'})
  <-[:REFERENCES {fieldName: 'uid'}]-(content)
MATCH (content)-[:REFERENCES]->(missing:Entity {deleted: true})
RETURN author.label, count(DISTINCT content) AS broken_pages
ORDER BY broken_pages DESC;
```

### File usage — which content stores which assets

```cypher
MATCH (content:Entity)-[:REFERENCES]->(:Entity {entityType: 'file'})
      -[:STORES]->(f:File)
RETURN f.uri, f.bytes, count(content) AS used_by
ORDER BY used_by DESC, f.bytes DESC
LIMIT 50;
```

## Drush commands

| Command                          | Alias    | Purpose |
|----------------------------------|----------|---------|
| `content-graph:neo4j-status`     | `cgn-st` | Connection + node/edge counts. Smoke test after install. |
| `content-graph:neo4j-sync`       | `cgn-s`  | Bulk reconcile. Walks the SQL projection. `--entity-types=node,paragraph`, `--no-progress` available. |
| `content-graph:neo4j-rebuild`    | `cgn-r`  | Purges the `:Entity`/`:File` subgraph and re-syncs. Use after Cypher schema changes. |
| `content-graph:neo4j-query`      | `cgn-q`  | Run an arbitrary Cypher query and table-print the result. Operator escape hatch. |

## Cross-CMS migration

The `:Entity` / `:File` schema is intentionally generic: entity type
and bundle are properties on the node, not labels. A target adapter
(`drupal-to-sanity`, `drupal-to-contentful`, …) can read from Neo4j
via Cypher, walk the graph in dependency order, and emit target-CMS
API calls without ever speaking Drupal.

The package zip format (`drush content-graph:export-package`) is
already portable on its own — sites that want straight CMS-to-CMS
migration without graph analytics can skip Neo4j entirely. Use this
submodule when graph queries on the migrated data are part of the
goal, or when the target tooling already speaks Cypher.

## Tests

```bash
ddev exec ./vendor/bin/phpunit -c docroot/core/phpunit.xml.dist \
  docroot/modules/custom/content_graph/modules/content_graph_neo4j/tests
```

Unit suite (17 tests, 48 assertions, no real Neo4j required):

- `Neo4jSyncTest` mocks the laudis `ClientInterface` and captures
  every Cypher statement the sync issues. Asserts constraint
  creation runs once per request, entity upserts use the correct
  parameters, outgoing edges are replaced (not merged), file
  entities trigger the `:File` + `:STORES` pair, deletes scope to
  the right labels, purge wipes both subgraphs, and bulk reconcile
  walks the projection iterator correctly.
- `Neo4jClientFactoryTest` covers the `$settings` validation paths.
- `Neo4jSyncQueueWorkerTest` exercises the queue worker's routing
  and failure-isolation behavior.

Kernel coverage against a live Neo4j is left to opt-in environments
(set `CONTENT_GRAPH_NEO4J_TEST_URI` and run the kernel suite); the
unit suite verifies the Cypher contract without server dependency.

## Operational notes

- **Connection failure ≠ Drupal failure.** Save/delete hooks log Neo4j
  errors and continue. A reachable-but-flaky Neo4j won't break content
  editing; the bulk reconcile command picks up the drift later.
- **Disk + memory.** Neo4j's footprint is proportional to entity +
  edge count. For a 50k-entity site expect roughly 100–300 MB of
  Neo4j storage and a low-hundreds-of-MB memory footprint with
  default JVM heap.
- **Uninstall** drops the `:Entity` / `:File` subgraph from Neo4j by
  default (configurable via `purge_on_uninstall`). Other graphs in
  the same Neo4j database are not touched.
- **Conflict-free.** This is a one-way mirror; Neo4j is rebuilt from
  SQL, not the other way around. If Neo4j gets manually edited and
  diverges from SQL, run `content-graph:neo4j-rebuild` to restore.
