# Decision 0004: Render-pipeline graph attachment

**Status:** deferred
**Date:** 2026-07-27
**Owner:** content_graph maintainers
**Affects:** main `content_graph` module (a would-be `hook_entity_view` integration)

## Context

A proposed feature: when a content entity is rendered on its canonical
page, attach the pre-assembled graph data (the entity's normalized
`document` payload and/or its dependency closure) to the render build,
so anonymous traffic does not pay for cold-cache SQL. The data source
would be operator-configurable (local projection DB, Neo4j, or
ArangoDB), with a plugin-style backend selector added later.

This ADR records why the feature is deferred so it is not
re-litigated without new information.

## Decision

Do not build render-pipeline graph attachment now. The premise does
not hold against the current architecture, and the configurable-
backend half is high effort for little return.

### 1. There is no render-time consumer today

The main module has no `hook_entity_view` integration. Rendering an
entity runs zero graph queries. Graph closure SQL executes only on the
per-entity preview tab and the headless API endpoint, never on the
canonical page. There is no existing cold-cache cost on the render
path to remove; the feature would add graph work in anticipation of a
consumer that does not exist.

### 2. Anonymous traffic is already the best-cached case

With Internal Page Cache, Dynamic Page Cache, and any CDN or reverse
proxy in front, the first anonymous request after invalidation builds
and caches the page. Every subsequent request returns cached HTML with
no PHP or SQL. Pre-attaching graph data would only affect that single
cold build, not the traffic that follows it.

### 3. The data is already denormalized and indexed

The `document` column on `content_graph_entity` is the pre-assembled,
redacted payload, and `GraphTraversal::dependencyClosure()` is an
indexed recursive CTE, not a live re-computation. Even the cold build
is an indexed read measured in milliseconds. The saving on offer is
marginal.

### 4. The configurable-backend half is high effort and likely slower

The part that carried most of the effort bought the least:

- No read abstraction exists. `Neo4jSyncInterface` and
  `ArangoDbSyncInterface` are write-only mirrors (`syncEntity`,
  `deleteEntity`, `bulkSync`, `purge`). `GraphTraversal` is bound to
  SQL. Reading a document or closure back from Neo4j (Cypher) or
  ArangoDB (AQL) is net-new code.
- The connectors are not plugins. The only attribute-based plugin type
  (`#[ContentGraphProvider]`) is per-entity-type, not per-backend. A
  selectable source needs a new backend plugin type plus a config
  selector.
- A per-request Bolt or HTTP round-trip to a remote store is generally
  slower than the local indexed query, which undercuts the stated
  goal. Remote backends serve a single-source-of-graph-truth goal, not
  a latency goal.

## Reconsider when

A real render-time consumer appears, for example a related-content
graph widget, a frontend that needs the closure inlined, or a RAG or
embedding step that runs live traversal on every uncached build.

At that point the correct fix is almost certainly smaller than this
scope: cache-tag that consumer's build and have it read the existing
`document` or closure. Do not reach for a new hook plus a backend
plugin system unless a consumer genuinely needs a remote source.

## Notes for any future implementation

- Mechanism is `hook_entity_view` (or `hook_ENTITY_TYPE_view`), not a
  decorator of `EntityViewController`. The canonical entity route uses
  the `_entity_view` default handled by a controller the resolver
  builds, so it is not a decoratable service. The view hook is where
  render-cache and cache-tag integration live and it composes across
  every entity type without route surgery.
- Gate on both conditions the original request named: the matched
  provider's `supports()` returns true, and a `content_graph_entity`
  row exists for the entity.
- "Stays updated when cache is vacated" is satisfied by tagging the
  build with the cache tags of every entity in the closure
  (`node:12`, `media:3`, and so on). A change to any closure member
  then invalidates the host page's cached build.
- Access safety on anonymous output: attaching the entity's own
  `document` is safe because it is already redacted by
  `SensitiveFieldRedactor`. Attaching the full closure into anonymous
  output would leak the existence and labels of entities the viewer
  may not be allowed to see. The API path guards this with
  `GraphAccessWrapper::filterClosure()`; an equivalent filter, or
  restricting the payload to the root document, would be required.
- The "dynamic later" backend selection is a `GraphReadBackendInterface`
  plus an attribute-based backend plugin type mirroring
  `#[ContentGraphProvider]`, with each submodule registering its
  backend and config choosing the active plugin id.

## Out of scope

- Backend read implementations for Neo4j and ArangoDB. Both stores are
  write-only mirrors today. See decision 4.
- A graph read backend plugin type. Only worth introducing alongside a
  consumer that needs a selectable or remote source.
