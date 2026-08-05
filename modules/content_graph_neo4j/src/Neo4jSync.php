<?php

declare(strict_types=1);

namespace Drupal\content_graph_neo4j;

use Drupal\content_graph\GraphDatabaseInterface;
use Drupal\Core\Language\LanguageManagerInterface;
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
 *   (:Entity:<EntityType> {entityType, uuid, drupalId?, bundle?, label?,
 *             langcode?, langcodes?, contentHash?, deleted})
 *   (:Entity)-[:REFERENCES {fieldName, edgeKind, delta,
 *                           sourceRevisionId?, targetRevisionId?}]->(:Entity)
 *   (:File   {uuid, uri?, sha256?, bytes?, mimeType?})
 *   (:Entity)-[:STORES]->(:File)
 *
 * Constraint: (entityType, uuid) unique on :Entity; uuid unique on :File.
 *
 * Every entity carries a second label derived from its type, so a node is
 * both `:Entity` and `:Node`, `:Media`, `:TaxonomyTerm` and so on. Labels
 * are Neo4j's type mechanism and what the planner and the Graph Data
 * Science library both key on: GDS projects subgraphs by label, so a single
 * `:Entity` label would make it impossible to project, say, only nodes and
 * terms for a similarity or community run, which is most of the reason to
 * mirror into Neo4j at all.
 *
 * `:Entity` is deliberately **language-neutral**: one node per
 * (entityType, uuid), not per translation. The SQL projection stores one
 * row per (entity_type, uuid, langcode), but the edge table has no target
 * language, so relationships are language-neutral and per-language nodes
 * could not be wired up coherently. The scalar properties therefore come
 * from the site's default-language row when one exists, chosen
 * deterministically rather than by whichever row happened to sync last,
 * and `langcodes` lists every language present so a consumer can tell
 * translations exist.
 */
final class Neo4jSync implements Neo4jSyncInterface {

  /**
   * Set once per request, after ensureConstraints() runs successfully.
   */
  private bool $constraintsReady = FALSE;


  /**
   * Whether the missing-configuration error has already been logged.
   */
  private bool $warnedUnconfigured = FALSE;

  public function __construct(
    private readonly ClientInterface|NullNeo4jClient $neo4j,
    private readonly GraphDatabaseInterface $graphDatabase,
    private readonly LoggerInterface $logger,
    private readonly LanguageManagerInterface $languageManager,
  ) {
  }

  /**
   * Whether the mirror can run, logging once when it cannot.
   *
   * The client is NULL when no connection is configured. That used to
   * throw from the factory, which meant enabling this module without
   * settings broke every request and Drush command, including ones with
   * no interest in Neo4j. Skipping here keeps the failure confined to
   * the mirror while still reporting it, since silently doing nothing was
   * the outcome the original exception existed to prevent.
   *
   * Logged once per instance rather than per entity, because the alternative
   * is a watchdog entry for every save on a misconfigured site.
   */
  private function unavailable(): bool {
    if (!$this->neo4j instanceof NullNeo4jClient) {
      return FALSE;
    }
    if (!$this->warnedUnconfigured) {
      $this->warnedUnconfigured = TRUE;
      $this->logger->error('Neo4j mirror is enabled but not configured, so nothing is being mirrored. Set the connection details in settings.php.');
    }
    return TRUE;
  }

  /**
   * Picks the row whose scalars represent the entity, deterministically.
   *
   * The projection holds one row per language. Taking `$rows[0]` made the
   * mirrored label and contentHash depend on row order, so a translated
   * entity's node showed whichever language synced last. Prefers the
   * site default language, then falls back to the lowest langcode so the
   * result is stable even when the default is not translated.
   *
   * @param list<array<string, mixed>> $rows
   *   Projection rows for one entity, one per language.
   *
   * @return array<string, mixed>|null
   *   The representative row, or NULL when there are none.
   */
  private function representativeRow(array $rows): ?array {
    if ($rows === []) {
      return NULL;
    }
    $default = $this->languageManager->getDefaultLanguage()->getId();
    foreach ($rows as $row) {
      if ((string) ($row['langcode'] ?? '') === $default) {
        return $row;
      }
    }
    usort($rows, static fn (array $a, array $b): int => (string) ($a['langcode'] ?? '') <=> (string) ($b['langcode'] ?? ''));
    return $rows[0];
  }

  /**
   * Derives the type label for an entity type ID.
   *
   * Cypher cannot parameterise a label, so this is interpolated into the
   * statement. Drupal entity type IDs are machine names, and anything not
   * matching that shape is refused rather than escaped, so no caller-
   * supplied string can reach the query.
   *
   * @param string $entityType
   *   The entity type ID, for example `taxonomy_term`.
   *
   * @return string|null
   *   A PascalCase label such as `TaxonomyTerm`, or NULL when the ID is
   *   not a plain machine name.
   */
  private function typeLabel(string $entityType): ?string {
    if (preg_match('/^[a-z][a-z0-9_]*$/', $entityType) !== 1) {
      return NULL;
    }
    return str_replace('_', '', ucwords($entityType, '_'));
  }

  /**
   * {@inheritdoc}
   */
  public function ensureConstraints(): void {
    if ($this->unavailable()) {
      return;
    }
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
    if ($this->unavailable()) {
      return;
    }
    $this->ensureConstraints();
    $rows = $this->graphDatabase->rows('content_graph_entity', [
      'entity_type' => $entityType,
      'uuid' => $uuid,
    ]);
    $row = $this->representativeRow($rows);
    if ($row === NULL) {
      // Entity isn't in the SQL projection (yet) — nothing to mirror.
      // Don't synthesize a Neo4j node from thin air; callers should
      // ensure the SQL row exists first via the live indexer.
      return;
    }
    $langcodes = [];
    foreach ($rows as $candidate) {
      $code = (string) ($candidate['langcode'] ?? '');
      if ($code !== '' && !in_array($code, $langcodes, TRUE)) {
        $langcodes[] = $code;
      }
    }
    sort($langcodes);
    $this->upsertEntityNode($row, $langcodes);
    $this->replaceOutgoingEdges($entityType, $uuid);
    if ($entityType === 'file') {
      $this->upsertFileAsset($uuid);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function deleteEntity(string $entityType, string $uuid): void {
    if ($this->unavailable()) {
      return;
    }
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
    if ($this->unavailable()) {
      return ['entities' => 0, 'edges' => 0, 'deleted' => 0];
    }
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
    if ($this->unavailable()) {
      return;
    }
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
   * @param list<string> $langcodes
   *   Every language present for this entity, so a consumer can tell that
   *   translations exist even though the node itself is language-neutral.
   */
  private function upsertEntityNode(array $row, array $langcodes = []): void {
    $label = $this->typeLabel((string) $row['entity_type']);
    // MERGE stays on the constrained (entityType, uuid) pattern so the
    // uniqueness index is used; the type label is added afterwards.
    $setLabel = $label === NULL ? '' : 'n:' . $label . ', ';
    $this->neo4j->run(
      'MERGE (n:Entity {entityType: $entityType, uuid: $uuid}) '
      . 'SET ' . $setLabel . 'n += $props',
      [
        'entityType' => (string) $row['entity_type'],
        'uuid' => (string) $row['uuid'],
        'props' => [
          'drupalId' => isset($row['drupal_id']) ? (string) $row['drupal_id'] : NULL,
          'bundle' => $row['bundle'] ?? NULL,
          'label' => $row['label'] ?? NULL,
          'langcode' => $row['langcode'] ?? NULL,
          'contentHash' => $row['content_hash'] ?? NULL,
          'langcodes' => $langcodes,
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
      $sourceLabel = $this->typeLabel((string) $edge['source_entity_type']);
      $targetLabel = $this->typeLabel((string) $edge['target_entity_type']);
      $labelSets = ($sourceLabel === NULL ? '' : 'SET src:' . $sourceLabel . ' ')
        . ($targetLabel === NULL ? '' : 'SET tgt:' . $targetLabel . ' ');
      $this->neo4j->run(
        'MERGE (src:Entity {entityType: $sourceType, uuid: $sourceUuid}) '
        . 'MERGE (tgt:Entity {entityType: $targetType, uuid: $targetUuid}) '
        . $labelSets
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
