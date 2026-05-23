<?php

declare(strict_types=1);

namespace Drupal\content_graph_neo4j;

use Drupal\content_graph\GraphDatabaseInterface;
use Laudis\Neo4j\Contracts\ClientInterface;
use Psr\Log\LoggerInterface;

/**
 * Default Neo4j mirror implementation.
 *
 * Reads from the SQL projection (`content_graph_entity`, `content_graph_edge`,
 * `content_graph_asset`) and pushes Cypher MERGE statements to Neo4j. Every
 * write is idempotent so partial-failure retries are safe.
 *
 * Cypher schema (the only "schema" this module owns in Neo4j):
 *
 *   (:Entity {entityType, uuid, drupalId?, bundle?, label?,
 *             langcode?, contentHash?, deleted})
 *   (:Entity)-[:REFERENCES {fieldName, edgeKind, delta,
 *                           sourceRevisionId?, targetRevisionId?}]->(:Entity)
 *   (:File   {uuid, uri?, sha256?, bytes?, mimeType?})
 *   (:Entity)-[:STORES]->(:File)
 *
 * Constraint: (entityType, uuid) unique on :Entity; uuid unique on :File.
 */
final class Neo4jSync implements Neo4jSyncInterface {

  /**
   * Set once per request, after ensureConstraints() runs successfully.
   */
  private bool $constraintsReady = FALSE;

  public function __construct(
    private readonly ClientInterface $neo4j,
    private readonly GraphDatabaseInterface $graphDatabase,
    private readonly LoggerInterface $logger,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function ensureConstraints(): void {
    if ($this->constraintsReady) {
      return;
    }
    $this->neo4j->run(
      'CREATE CONSTRAINT entity_uuid IF NOT EXISTS '
      . 'FOR (e:Entity) REQUIRE (e.entityType, e.uuid) IS UNIQUE'
    );
    $this->neo4j->run(
      'CREATE CONSTRAINT file_uuid IF NOT EXISTS '
      . 'FOR (f:File) REQUIRE f.uuid IS UNIQUE'
    );
    $this->constraintsReady = TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function syncEntity(string $entityType, string $uuid): void {
    $this->ensureConstraints();
    $rows = $this->graphDatabase->rows('content_graph_entity', [
      'entity_type' => $entityType,
      'uuid' => $uuid,
    ]);
    $row = $rows[0] ?? NULL;
    if ($row === NULL) {
      // Entity isn't in the SQL projection (yet) — nothing to mirror.
      // Don't synthesize a Neo4j node from thin air; callers should
      // ensure the SQL row exists first via the live indexer.
      return;
    }
    $this->upsertEntityNode($row);
    $this->replaceOutgoingEdges($entityType, $uuid);
    if ($entityType === 'file') {
      $this->upsertFileAsset($uuid);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function deleteEntity(string $entityType, string $uuid): void {
    $this->ensureConstraints();
    // DETACH DELETE drops the node AND every relationship touching it.
    $this->neo4j->run(
      'MATCH (n:Entity {entityType: $entityType, uuid: $uuid}) DETACH DELETE n',
      ['entityType' => $entityType, 'uuid' => $uuid],
    );
    if ($entityType === 'file') {
      $this->neo4j->run(
        'MATCH (f:File {uuid: $uuid}) DETACH DELETE f',
        ['uuid' => $uuid],
      );
    }
  }

  /**
   * {@inheritdoc}
   */
  public function bulkSync(array $entityTypes = [], ?callable $progress = NULL): array {
    $this->ensureConstraints();
    $conditions = ['deleted' => 0];
    if ($entityTypes !== []) {
      $conditions['entity_type'] = $entityTypes;
    }
    $counts = ['entities' => 0, 'edges' => 0, 'deleted' => 0];
    foreach ($this->graphDatabase->iterate('content_graph_entity', $conditions) as $row) {
      $this->upsertEntityNode($row);
      $counts['entities']++;
      $counts['edges'] += $this->replaceOutgoingEdges(
        (string) $row['entity_type'],
        (string) $row['uuid'],
      );
      if (($row['entity_type'] ?? '') === 'file') {
        $this->upsertFileAsset((string) $row['uuid']);
      }
      if ($progress !== NULL && $counts['entities'] % 50 === 0) {
        $progress($counts['entities'], 0);
      }
    }
    // Sweep tombstones: anything marked deleted in SQL is removed from
    // Neo4j too. Keeps the mirror coherent across re-enables of types
    // that were skipped in earlier runs.
    foreach ($this->graphDatabase->iterate('content_graph_entity', ['deleted' => 1]) as $row) {
      $this->deleteEntity(
        (string) $row['entity_type'],
        (string) $row['uuid'],
      );
      $counts['deleted']++;
    }
    if ($progress !== NULL) {
      $progress($counts['entities'], $counts['entities']);
    }
    return $counts;
  }

  /**
   * {@inheritdoc}
   */
  public function purge(): void {
    // Scoped to labels this module owns. Other graphs in the same
    // Neo4j database are untouched.
    $this->neo4j->run('MATCH (n:Entity) DETACH DELETE n');
    $this->neo4j->run('MATCH (f:File) DETACH DELETE f');
    $this->logger->info('Purged :Entity and :File subgraph from Neo4j.');
  }

  /**
   * MERGEs one entity node, replacing all property values from the row.
   *
   * @param array<string, mixed> $row
   *   A content_graph_entity row.
   */
  private function upsertEntityNode(array $row): void {
    $this->neo4j->run(
      'MERGE (n:Entity {entityType: $entityType, uuid: $uuid}) '
      . 'SET n += $props',
      [
        'entityType' => (string) $row['entity_type'],
        'uuid' => (string) $row['uuid'],
        'props' => [
          'drupalId' => isset($row['drupal_id']) ? (string) $row['drupal_id'] : NULL,
          'bundle' => $row['bundle'] ?? NULL,
          'label' => $row['label'] ?? NULL,
          'langcode' => $row['langcode'] ?? NULL,
          'contentHash' => $row['content_hash'] ?? NULL,
          'deleted' => (bool) ($row['deleted'] ?? FALSE),
        ],
      ],
    );
  }

  /**
   * Replaces all REFERENCES edges originating from one entity.
   *
   * Drops every outgoing relationship first, then re-creates from the
   * SQL projection. Avoids stale edges when a field is changed and a
   * previously-referenced target is no longer referenced.
   *
   * @return int
   *   Number of edges written.
   */
  private function replaceOutgoingEdges(string $entityType, string $uuid): int {
    $this->neo4j->run(
      'MATCH (src:Entity {entityType: $entityType, uuid: $uuid}) '
      . '-[r:REFERENCES]->() DELETE r',
      ['entityType' => $entityType, 'uuid' => $uuid],
    );
    $edges = $this->graphDatabase->rows('content_graph_edge', [
      'source_entity_type' => $entityType,
      'source_uuid' => $uuid,
    ]);
    $count = 0;
    foreach ($edges as $edge) {
      $targetUuid = $edge['target_uuid'] ?? NULL;
      if ($targetUuid === NULL || $targetUuid === '') {
        // Unresolved targets (no UUID) can't be modeled as Neo4j
        // relationships pointing at a specific node. Skip them — the
        // SQL projection still records them in `missing`.
        continue;
      }
      $this->neo4j->run(
        'MERGE (src:Entity {entityType: $sourceType, uuid: $sourceUuid}) '
        . 'MERGE (tgt:Entity {entityType: $targetType, uuid: $targetUuid}) '
        . 'MERGE (src)-[r:REFERENCES {fieldName: $fieldName, delta: $delta}]->(tgt) '
        . 'SET r.edgeKind = $edgeKind, '
        . '    r.sourceRevisionId = $sourceRevisionId, '
        . '    r.targetRevisionId = $targetRevisionId',
        [
          'sourceType' => (string) $edge['source_entity_type'],
          'sourceUuid' => (string) $edge['source_uuid'],
          'targetType' => (string) $edge['target_entity_type'],
          'targetUuid' => (string) $targetUuid,
          'fieldName' => (string) $edge['field_name'],
          'delta' => (int) ($edge['delta'] ?? 0),
          'edgeKind' => (string) ($edge['edge_kind'] ?? ''),
          'sourceRevisionId' => $edge['source_revision_id'] ?? NULL,
          'targetRevisionId' => $edge['target_revision_id'] ?? NULL,
        ],
      );
      $count++;
    }
    return $count;
  }

  /**
   * Upserts file metadata alongside the :Entity node and links them.
   *
   * The `:Entity` node already exists by the time this runs (called from
   * syncEntity after upsertEntityNode). The `:File` node carries the byte-
   * level metadata; `(:Entity)-[:STORES]->(:File)` links the two so file
   * queries can pivot through entity context.
   */
  private function upsertFileAsset(string $uuid): void {
    $rows = $this->graphDatabase->rows('content_graph_asset', ['file_uuid' => $uuid]);
    $asset = $rows[0] ?? NULL;
    if ($asset === NULL) {
      return;
    }
    $this->neo4j->run(
      'MERGE (f:File {uuid: $uuid}) SET f += $props '
      . 'WITH f '
      . 'MATCH (e:Entity {entityType: "file", uuid: $uuid}) '
      . 'MERGE (e)-[:STORES]->(f)',
      [
        'uuid' => $uuid,
        'props' => [
          'uri' => $asset['uri'] ?? NULL,
          'sha256' => $asset['sha256'] ?? NULL,
          'bytes' => isset($asset['size']) ? (int) $asset['size'] : NULL,
          'mimeType' => $asset['mime'] ?? NULL,
        ],
      ],
    );
  }

}
