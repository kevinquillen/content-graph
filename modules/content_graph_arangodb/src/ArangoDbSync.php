<?php

declare(strict_types=1);

namespace Drupal\content_graph_arangodb;

use ArangoDBClient\EdgeDefinition;
use ArangoDBClient\Collection as ArangoCollection;
use ArangoDBClient\CollectionHandler;
use ArangoDBClient\Connection;
use ArangoDBClient\Graph as ArangoGraph;
use ArangoDBClient\GraphHandler;
use ArangoDBClient\ServerException;
use ArangoDBClient\Statement;
use Drupal\content_graph\GraphDatabaseInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Psr\Log\LoggerInterface;

/**
 * ArangoDB mirror implementation.
 *
 * Mirrors the SQL projection PLUS each entity's normalized field
 * payload into ArangoDB. Three collections + one named graph:
 *
 *   entities     — vertex collection, _key = "{entityType}:{uuid}"
 *   files        — vertex collection, _key = file uuid
 *   references   — edge collection, _from/_to point at entities or files
 *   content_graph — named graph definition tying them together
 *
 * Every write is idempotent (AQL UPSERT...INSERT...REPLACE) so retries
 * after a partial failure are safe.
 */
class ArangoDbSync implements ArangoDbSyncInterface {

  public const COLLECTION_ENTITIES = 'cg_entities';
  public const COLLECTION_FILES = 'cg_files';
  public const COLLECTION_REFERENCES = 'cg_references';
  public const GRAPH_NAME = 'content_graph';

  /**
   * Set once per request after ensureSchema() runs successfully.
   */
  private bool $schemaReady = FALSE;


  /**
   * Whether the missing-configuration error has already been logged.
   */
  private bool $warnedUnconfigured = FALSE;

  public function __construct(
    private readonly Connection|NullArangoDbClient $arango,
    private readonly GraphDatabaseInterface $graphDatabase,
    private readonly EntityRepositoryInterface $entityRepository,
    private readonly EntityPayloadProviderInterface $payloadProvider,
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
   * no interest in ArangoDB. Skipping here keeps the failure confined to
   * the mirror while still reporting it, since silently doing nothing was
   * the outcome the original exception existed to prevent.
   *
   * Logged once per instance rather than per entity, because the alternative
   * is a watchdog entry for every save on a misconfigured site.
   */
  private function unavailable(): bool {
    if (!$this->arango instanceof NullArangoDbClient) {
      return FALSE;
    }
    if (!$this->warnedUnconfigured) {
      $this->warnedUnconfigured = TRUE;
      $this->logger->error('ArangoDB mirror is enabled but not configured, so nothing is being mirrored. Set the connection details in settings.php.');
    }
    return TRUE;
  }

  /**
   * Picks the row whose scalars represent the entity, deterministically.
   *
   * The projection holds one row per language, while `_key` is
   * "{entityType}:{uuid}" with no language in it, so the mirrored document
   * is language-neutral. Taking the first row made its contents depend on
   * row order, so a translated entity showed whichever language synced
   * last. Prefers the site default language, then the lowest langcode so
   * the result is stable even when the default is not translated.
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
   * {@inheritdoc}
   */
  public function ensureSchema(): void {
    if ($this->unavailable()) {
      return;
    }
    if ($this->schemaReady) {
      return;
    }
    $this->createCollectionIfMissing(self::COLLECTION_ENTITIES, ArangoCollection::TYPE_DOCUMENT);
    $this->createCollectionIfMissing(self::COLLECTION_FILES, ArangoCollection::TYPE_DOCUMENT);
    $this->createCollectionIfMissing(self::COLLECTION_REFERENCES, ArangoCollection::TYPE_EDGE);
    $this->createGraphIfMissing();
    $this->schemaReady = TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function syncEntity(string $entityType, string $uuid): void {
    if ($this->unavailable()) {
      return;
    }
    $this->ensureSchema();
    $rows = $this->graphDatabase->rows('content_graph_entity', [
      'entity_type' => $entityType,
      'uuid' => $uuid,
    ]);
    $row = $this->representativeRow($rows);
    if ($row === NULL) {
      // No SQL row, no mirror. ArangoDbSync never synthesizes documents.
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
    $document = $this->buildEntityDocument($row);
    $document['langcodes'] = $langcodes;
    $this->upsertDocument(self::COLLECTION_ENTITIES, $document['_key'], $document);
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
    $this->ensureSchema();
    $entityKey = $this->key($entityType, $uuid);
    // Drop every edge pointing at or away from this entity, then the
    // document itself. UPSERT-style would leave orphan edges around.
    $this->execute(
      'FOR e IN @@edges FILTER e._from == @key OR e._to == @key REMOVE e IN @@edges',
      [
        '@edges' => self::COLLECTION_REFERENCES,
        'key' => self::COLLECTION_ENTITIES . '/' . $entityKey,
      ],
    );
    $this->execute(
      'FOR d IN @@entities FILTER d._key == @key REMOVE d IN @@entities',
      ['@entities' => self::COLLECTION_ENTITIES, 'key' => $entityKey],
    );
    if ($entityType === 'file') {
      $this->execute(
        'FOR f IN @@files FILTER f._key == @key REMOVE f IN @@files',
        ['@files' => self::COLLECTION_FILES, 'key' => $uuid],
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
    $this->ensureSchema();
    $conditions = ['deleted' => 0];
    if ($entityTypes !== []) {
      $conditions['entity_type'] = $entityTypes;
    }
    $counts = ['entities' => 0, 'edges' => 0, 'deleted' => 0];
    foreach ($this->graphDatabase->iterate('content_graph_entity', $conditions) as $row) {
      $document = $this->buildEntityDocument($row);
      $this->upsertDocument(self::COLLECTION_ENTITIES, $document['_key'], $document);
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
    // Sweep tombstones — SQL rows flagged deleted=1 get removed from
    // ArangoDB too so the mirror tracks the source.
    foreach ($this->graphDatabase->iterate('content_graph_entity', ['deleted' => 1]) as $row) {
      $this->deleteEntity((string) $row['entity_type'], (string) $row['uuid']);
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
    $handler = new CollectionHandler($this->arango);
    $graphHandler = new GraphHandler($this->arango);
    // Drop the named graph first so collection drops don't fight
    // active graph definitions. dropCollections=false because we
    // drop them explicitly below — leaves room to skip files/refs
    // selectively in a future v2 if needed.
    try {
      $graphHandler->dropGraph(self::GRAPH_NAME, FALSE);
    }
    catch (ServerException $e) {
      $this->logIfUnexpected($e, 'graph drop');
    }
    foreach ([self::COLLECTION_REFERENCES, self::COLLECTION_ENTITIES, self::COLLECTION_FILES] as $collection) {
      try {
        $handler->drop($collection);
      }
      catch (ServerException $e) {
        $this->logIfUnexpected($e, sprintf('collection drop (%s)', $collection));
      }
    }
    $this->schemaReady = FALSE;
    $this->logger->info('Purged content_graph collections from ArangoDB.');
  }

  /**
   * Builds the document payload for one content_graph_entity row.
   *
   * Includes the normalized field body when the live entity can be
   * loaded. When it can't (deleted in Drupal mid-sync, missing
   * provider, etc.), the document still lands with the projection
   * metadata so consumers see a tombstone-shaped record.
   */
  private function buildEntityDocument(array $row): array {
    $entityType = (string) $row['entity_type'];
    $uuid = (string) $row['uuid'];
    $key = $this->key($entityType, $uuid);
    $document = [
      '_key' => $key,
      'entityType' => $entityType,
      'uuid' => $uuid,
      'drupalId' => isset($row['drupal_id']) ? (string) $row['drupal_id'] : NULL,
      'bundle' => $row['bundle'] ?? NULL,
      'label' => $row['label'] ?? NULL,
      'langcode' => $row['langcode'] ?? NULL,
      'contentHash' => $row['content_hash'] ?? NULL,
      'deleted' => (bool) ($row['deleted'] ?? FALSE),
    ];
    $entity = $this->loadLiveEntity($entityType, $uuid);
    $document['fields'] = $entity !== NULL ? $this->payloadProvider->getFields($entity) : [];
    return $document;
  }

  /**
   * Loads the live entity for payload normalization.
   *
   * Returns NULL if the entity has been deleted from Drupal already;
   * callers fall back to a metadata-only document in that case.
   */
  private function loadLiveEntity(string $entityType, string $uuid): ?EntityInterface {
    try {
      $entity = $this->entityRepository->loadEntityByUuid($entityType, $uuid);
      return $entity instanceof EntityInterface ? $entity : NULL;
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /**
   * Replaces every outgoing edge for one entity.
   *
   * Drops then re-creates from the SQL projection. Avoids stale edges
   * when a field is changed and a previously-referenced target is no
   * longer referenced.
   *
   * @return int
   *   Number of edges written.
   */
  private function replaceOutgoingEdges(string $entityType, string $uuid): int {
    $sourceKey = self::COLLECTION_ENTITIES . '/' . $this->key($entityType, $uuid);
    $this->execute(
      'FOR e IN @@edges FILTER e._from == @key REMOVE e IN @@edges',
      ['@edges' => self::COLLECTION_REFERENCES, 'key' => $sourceKey],
    );
    $edges = $this->graphDatabase->rows('content_graph_edge', [
      'source_entity_type' => $entityType,
      'source_uuid' => $uuid,
    ]);
    $count = 0;
    foreach ($edges as $edge) {
      $targetUuid = $edge['target_uuid'] ?? NULL;
      if ($targetUuid === NULL || $targetUuid === '') {
        // Unresolved edges (no UUID) can't be modeled as edges
        // pointing at a specific document. Skip — the SQL projection
        // still records them in `missing`.
        continue;
      }
      $targetType = (string) $edge['target_entity_type'];
      $targetCollection = $targetType === 'file'
        ? self::COLLECTION_FILES
        : self::COLLECTION_ENTITIES;
      $targetKey = $targetType === 'file'
        ? (string) $targetUuid
        : $this->key($targetType, (string) $targetUuid);
      $edgeKey = sprintf(
        '%s__%s_%d__%s',
        $this->key($entityType, $uuid),
        (string) $edge['field_name'],
        (int) ($edge['delta'] ?? 0),
        $this->key($targetType, (string) $targetUuid),
      );
      $this->execute(
        'UPSERT { _key: @key } '
        . 'INSERT @doc '
        . 'REPLACE @doc '
        . 'IN @@edges',
        [
          '@edges' => self::COLLECTION_REFERENCES,
          'key' => $edgeKey,
          'doc' => [
            '_key' => $edgeKey,
            '_from' => $sourceKey,
            '_to' => $targetCollection . '/' . $targetKey,
            'fieldName' => (string) $edge['field_name'],
            'edgeKind' => (string) ($edge['edge_kind'] ?? ''),
            'delta' => (int) ($edge['delta'] ?? 0),
            'sourceRevisionId' => $edge['source_revision_id'] ?? NULL,
            'targetRevisionId' => $edge['target_revision_id'] ?? NULL,
          ],
        ],
      );
      $count++;
    }
    return $count;
  }

  /**
   * Upserts file metadata into the files collection.
   */
  private function upsertFileAsset(string $uuid): void {
    $rows = $this->graphDatabase->rows('content_graph_asset', ['file_uuid' => $uuid]);
    $asset = $rows[0] ?? NULL;
    if ($asset === NULL) {
      return;
    }
    $document = [
      '_key' => $uuid,
      'uuid' => $uuid,
      'uri' => $asset['uri'] ?? NULL,
      'sha256' => $asset['sha256'] ?? NULL,
      'bytes' => isset($asset['size']) ? (int) $asset['size'] : NULL,
      'mimeType' => $asset['mime'] ?? NULL,
    ];
    $this->upsertDocument(self::COLLECTION_FILES, $uuid, $document);
  }

  /**
   * UPSERT-style document write via AQL.
   *
   * Single point of mutation which keeps tests' mocking surface narrow.
   */
  private function upsertDocument(string $collection, string $key, array $document): void {
    $this->execute(
      'UPSERT { _key: @key } INSERT @doc REPLACE @doc IN @@collection',
      ['@collection' => $collection, 'key' => $key, 'doc' => $document],
    );
  }

  /**
   * Executes one AQL statement with bind variables.
   *
   * Wrapped here (instead of inlined at call sites) so the unit
   * tests can override / spy on every statement issued.
   */
  protected function execute(string $aql, array $bindVars = []): void {
    $statement = new Statement($this->arango, [
      'query' => $aql,
      'bindVars' => $bindVars,
    ]);
    $statement->execute();
  }

  /**
   * Creates a collection if it doesn't exist.
   *
   * Idempotent on the "duplicate name" server error.
   */
  private function createCollectionIfMissing(string $name, int $type): void {
    $handler = new CollectionHandler($this->arango);
    try {
      $collection = new ArangoCollection($name);
      $collection->setType($type);
      $handler->create($collection);
    }
    catch (ServerException $e) {
      $this->logIfUnexpected($e, sprintf('collection create (%s)', $name));
    }
  }

  /**
   * Creates the module's named graph linking entities/files via references.
   *
   * No-op when the graph already exists.
   */
  private function createGraphIfMissing(): void {
    $handler = new GraphHandler($this->arango);
    try {
      $graph = new ArangoGraph(self::GRAPH_NAME);
      $graph->addEdgeDefinition(
        EdgeDefinition::createDirectedRelation(
          self::COLLECTION_REFERENCES,
          [self::COLLECTION_ENTITIES],
          [self::COLLECTION_ENTITIES, self::COLLECTION_FILES],
        ),
      );
      $handler->createGraph($graph);
    }
    catch (ServerException $e) {
      $this->logIfUnexpected($e, 'graph create');
    }
  }

  /**
   * Logs an ArangoDB server exception unless it is expected.
   *
   * "Already exists" and "not found" errors are no-ops for idempotent
   * operations and are ignored.
   */
  private function logIfUnexpected(ServerException $e, string $where): void {
    $code = $e->getServerCode();
    // 1207 = duplicate name; 1203 = collection not found;
    // 1924 = graph not found. All benign for idempotent ops.
    if (in_array($code, [1207, 1203, 1924], TRUE)) {
      return;
    }
    $this->logger->warning(
      'Unexpected ArangoDB error during @where: @code @msg',
      ['@where' => $where, '@code' => $code, '@msg' => $e->getMessage()],
    );
  }

  /**
   * Builds the canonical document key for an entity.
   *
   * ArangoDB document keys allow [A-Za-z0-9_:-.@()+,=;$!*'%] so the
   * entityType:uuid pattern is safe verbatim in the entities collection.
   */
  private function key(string $entityType, string $uuid): string {
    return $entityType . ':' . $uuid;
  }

}
