<?php

declare(strict_types=1);

namespace Drupal\content_graph;

use Drupal\content_graph\Plugin\ContentGraphProvider\ContentGraphProviderInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\Entity\ConfigEntityTypeInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\File\FileSystemInterface;

/**
 * Writes entity, revision, edge, and asset rows into the graph projection.
 */
final class GraphIndexer implements GraphIndexerInterface {

  /**
   * The sorted content graph providers.
   *
   * @var \Drupal\content_graph\Plugin\ContentGraphProvider\ContentGraphProviderInterface[]|null
   */
  private ?array $providers = NULL;

  /**
   * Memoized config-entity-type-id checks keyed by entity type ID.
   *
   * @var array<string, bool>
   */
  private array $configEntityTypeCache = [];

  /**
   * Constructs a graph indexer.
   *
   * @param \Drupal\content_graph\GraphDatabaseInterface $database
   *   The graph database gateway.
   * @param \Drupal\content_graph\GraphNormalizer $normalizer
   *   The entity normalizer.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\content_graph\ContentGraphProviderManagerInterface $providerManager
   *   The graph provider plugin manager.
   * @param \Drupal\Core\File\FileSystemInterface $fileSystem
   *   The file system service, used to resolve stream wrapper URIs.
   * @param \Drupal\content_graph\SensitiveFieldRedactor $redactor
   *   The sensitive field redactor.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   Supplies the entity type and bundle exclusions that scope the graph.
   * @param \Drupal\content_graph\TrashBridge $trash
   *   Answers whether the entity being indexed is in Trash's bin.
   */
  public function __construct(
    private readonly GraphDatabaseInterface $database,
    private readonly GraphNormalizer $normalizer,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly TimeInterface $time,
    private readonly ContentGraphProviderManagerInterface $providerManager,
    private readonly FileSystemInterface $fileSystem,
    private readonly SensitiveFieldRedactor $redactor,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly TrashBridge $trash,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function supports(EntityInterface $entity): bool {
    if ($this->isExcluded($entity)) {
      return FALSE;
    }
    return $this->provider($entity) !== NULL;
  }

  /**
   * Whether the site has excluded this entity's type or bundle.
   *
   * Checked here rather than at each caller because every path into the
   * projection funnels through supports(): the save hooks, the queue
   * worker, the live indexer, and the rebuild command. One gate means a
   * type cannot be excluded from editing yet still arrive via a backfill.
   *
   * Excluding a type removes it from dependency closures as well, so it
   * stops being carried along inside other entities' packages. Correct for
   * derived data such as path_alias, wrong for anything an editor authors,
   * which is why nothing is excluded by default.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity being considered.
   *
   * @return bool
   *   TRUE when configuration excludes it from the graph.
   */
  private function isExcluded(EntityInterface $entity): bool {
    $settings = $this->configFactory->get('content_graph.settings');
    $entityTypeId = $entity->getEntityTypeId();

    $types = $settings->get('disabled_entity_types') ?? [];
    if (is_array($types) && in_array($entityTypeId, $types, TRUE)) {
      return TRUE;
    }

    $bundles = $settings->get('disabled_bundles') ?? [];
    if (!is_array($bundles) || !isset($bundles[$entityTypeId]) || !is_array($bundles[$entityTypeId])) {
      return FALSE;
    }
    return in_array($entity->bundle(), $bundles[$entityTypeId], TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function indexEntity(EntityInterface $entity): void {
    if (!$this->supports($entity)) {
      return;
    }
    // Defense in depth: even if a provider's supports() lets an
    // entity through without a UUID, the projection's unique key on
    // (entity_type, uuid) would reject an empty-uuid row. Bail
    // explicitly so the failure is observable (not an obscure SQL
    // constraint violation) and the rest of the bulk run continues.
    $uuid = (string) $entity->uuid();
    if ($uuid === '') {
      return;
    }

    $now = $this->time->getRequestTime();
    $provider = $this->provider($entity);
    // Discovered once and reused for both the hash and the edge rows
    // below, since it walks every field on the entity.
    $edges = $provider?->discoverEdges($entity) ?? [];
    $normalized = $this->normalizer->normalize($entity) + [
      'provider' => $provider?->normalize($entity) ?? [],
    ];
    // Narrow the hash to the fields the provider says actually ship
    // in packages. Without this, volatile fields like a user's
    // access/login timestamps would flip the hash on every page
    // load, making the planner spuriously classify the entity as
    // create_revision even when nothing meaningful changed.
    $hashable = $provider?->hashableFields($entity);
    $hashableFor = $normalized;
    if (is_array($hashable) && isset($hashableFor['fields']) && is_array($hashableFor['fields'])) {
      $hashableFor['fields'] = array_intersect_key(
        $hashableFor['fields'],
        array_flip($hashable),
      );
    }
    // Drop the serial entity ID. The normalizer emits it alongside the
    // fields, and the provider allowlist above only narrows `fields`, so
    // without this the per-site auto-increment lands in the hash. Two
    // sites holding the same content then disagree whenever the local IDs
    // differ, which is guaranteed for anything an import created on the
    // target, since that site assigns its own serial. `uuid` stays; it is
    // the cross-site identity and is stable by definition.
    unset($hashableFor['id']);
    // Fold the outgoing references in. GraphNormalizer deliberately skips
    // reference-like fields so the stored document does not duplicate the
    // edge table, but the hash is computed from that same document and the
    // planner compares nothing else. Without this, which entities a node
    // points at is invisible to change detection: retagging a node,
    // swapping its author or hero media, or adding, removing and
    // reordering its paragraphs all left the hash untouched, so the
    // planner said skip_identical and the reference was never written to
    // the target. Layout escaped only because LayoutBuilderProvider
    // overrides normalize() and emits its own payload.
    $hashableFor['references'] = $this->referenceFingerprint($edges);
    $content_hash = $this->normalizer->hash($hashableFor);
    $revision_id = $this->revisionId($entity);
    $revision_key = $revision_id ?? '';
    $langcode = $this->langcode($entity);
    $published = $this->published($entity);
    $changed = $this->changed($entity);

    $this->database->upsert(
          'content_graph_entity', [
            'entity_type' => $entity->getEntityTypeId(),
            'uuid' => (string) $entity->uuid(),
          ], [
            'bundle' => $entity instanceof ContentEntityInterface ? $entity->bundle() : NULL,
            'drupal_id' => (string) $entity->id(),
            'langcode' => $langcode,
            'status' => $published,
            'label' => mb_substr((string) $entity->label(), 0, 512),
            'content_hash' => $content_hash,
            'changed' => $changed,
            // Reaching the indexer at all means the entity exists, so it is
            // not a tombstone. It may still be in the bin: with Trash a
            // soft delete is a save, so it arrives here as an ordinary
            // update rather than as a deletion, and the row has to carry
            // that or the graph reports trashed content as live.
            'deleted' => 0,
            'trashed' => $this->trash->isTrashed($entity) ? 1 : 0,
            'created_at' => $now,
            'updated_at' => $now,
            'document' => $this->buildDocumentJson($entity, $normalized, $content_hash, $langcode),
          ]
      );

    $this->database->upsert(
          'content_graph_revision', [
            'entity_type' => $entity->getEntityTypeId(),
            'uuid' => (string) $entity->uuid(),
            'revision_id' => $revision_key,
            'langcode' => $langcode ?? '',
          ], [
            'bundle' => $entity instanceof ContentEntityInterface ? $entity->bundle() : NULL,
            'drupal_id' => (string) $entity->id(),
            'revision_hash' => $content_hash,
            'default_revision' => $this->isDefaultRevision($entity) ? 1 : 0,
            'published' => $published,
            'created_at' => $now,
          ]
      );

    if ($this->isDefaultRevision($entity)) {
      $this->markOtherRevisionsNotDefault($entity, $revision_key, $langcode);
    }

    $this->deleteEdges($entity->getEntityTypeId(), (string) $entity->uuid(), $revision_id, $langcode);
    foreach ($edges as $edge) {
      // Edges to config entities (user roles, vocabularies, view modes, etc.)
      // are not graph dependencies — they belong to config deployment, not
      // content packaging. Skipping them keeps the missing-dependency report
      // focused on real content references.
      if ($this->isConfigEntityType((string) $edge['target_entity_type'])) {
        continue;
      }
      $this->database->connection()->insert('content_graph_edge')->fields($edge + ['created_at' => $now])->execute();
    }

    if ($entity->getEntityTypeId() === 'file') {
      $this->indexAsset($entity, $now);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function deleteEntity(string $entity_type, string $uuid): void {
    // Trashed goes back to 0 on the way to a tombstone. Emptying the bin
    // is a hard delete, and something that no longer exists is not in the
    // bin — leaving both flags set would describe a state that cannot be.
    $this->database->connection()->update('content_graph_entity')
      ->fields([
        'deleted' => 1,
        'trashed' => 0,
        'updated_at' => $this->time->getRequestTime(),
      ])
      ->condition('entity_type', $entity_type)
      ->condition('uuid', $uuid)
      ->execute();
    $this->database->connection()->delete('content_graph_edge')
      ->condition('source_entity_type', $entity_type)
      ->condition('source_uuid', $uuid)
      ->execute();
  }

  /**
   * Indexes known revisions for an entity using public storage APIs.
   *
   * Drupal core does not expose a generic all-revision-ID API for every
   * revisionable entity type. Where an entity-specific public API exists, such
   * as node storage's revisionIds(), every revision is indexed. Otherwise the
   * current default revision and latest revision are indexed.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The default entity used to discover revision storage.
   *
   * @return int
   *   The number of entity revisions indexed.
   */
  public function indexKnownRevisions(EntityInterface $entity): int {
    if (!$this->supports($entity)) {
      return 0;
    }

    $storage = $this->entityTypeManager->getStorage($entity->getEntityTypeId());
    // Entity types like file and user implement RevisionableInterface through
    // ContentEntityBase and are served by storage classes that implement
    // RevisionableStorageInterface, but their entity type definition declares
    // revisionable: false. Treat those as single-revision and short-circuit,
    // otherwise the revision walk below collects only NULL revision IDs and
    // the entity is silently dropped from the graph projection.
    if (!$entity->getEntityType()->isRevisionable() || !$entity instanceof RevisionableInterface || !$storage instanceof RevisionableStorageInterface) {
      $this->indexEntity($entity);
      return 1;
    }

    $revision_ids = [];
    if (method_exists($storage, 'revisionIds')) {
      $revision_ids = $storage->revisionIds($entity);
    }
    $latest_revision_id = $storage->getLatestRevisionId($entity->id());
    if ($latest_revision_id !== NULL) {
      $revision_ids[] = $latest_revision_id;
    }
    $revision_ids[] = $entity->getRevisionId();
    $revision_ids = array_values(array_unique(array_filter($revision_ids)));
    sort($revision_ids);

    $count = 0;
    foreach ($revision_ids as $revision_id) {
      $revision = $storage->loadRevision($revision_id);
      if ($revision instanceof EntityInterface) {
        $this->indexEntity($revision);
        $count++;
      }
    }
    return $count;
  }

  /**
   * Reduces discovered edges to the parts that mean the same on any site.
   *
   * Only the field the reference sits in, its position, and what it points
   * at. Deliberately excluded are the edge row's `source_revision_id` and
   * `target_id`, which are per-site serials: folding those in would make an
   * imported entity's hash diverge from its source the moment the target
   * assigned its own IDs, which is the divergence the rest of this method
   * works to avoid.
   *
   * Sorted here rather than trusting the provider's order, because
   * GraphNormalizer::hash() leaves lists in place and only sorts
   * associative arrays, so an unstable order would produce an unstable
   * hash.
   *
   * @param list<array<string, mixed>> $edges
   *   Edge rows as returned by the provider.
   *
   * @return list<array<string, mixed>>
   *   Portable reference rows in a deterministic order.
   */
  private function referenceFingerprint(array $edges): array {
    $rows = [];
    foreach ($edges as $edge) {
      $rows[] = [
        'field_name' => (string) ($edge['field_name'] ?? ''),
        'field_type' => (string) ($edge['field_type'] ?? ''),
        'delta' => (int) ($edge['delta'] ?? 0),
        'target_entity_type' => (string) ($edge['target_entity_type'] ?? ''),
        'target_uuid' => (string) ($edge['target_uuid'] ?? ''),
      ];
    }
    usort($rows, static fn (array $a, array $b): int => array_values($a) <=> array_values($b));
    return $rows;
  }

  /**
   * Deletes existing outgoing edges for one indexed source revision.
   *
   * @param string $entity_type
   *   The source entity type ID.
   * @param string $uuid
   *   The source entity UUID.
   * @param string|null $revision_id
   *   The source revision ID, or NULL for non-revisionable entities.
   * @param string|null $langcode
   *   The source language code, or NULL when unavailable.
   */
  private function deleteEdges(string $entity_type, string $uuid, ?string $revision_id, ?string $langcode): void {
    $query = $this->database->connection()->delete('content_graph_edge')
      ->condition('source_entity_type', $entity_type)
      ->condition('source_uuid', $uuid);
    $query->condition('source_revision_id', $revision_id);
    if ($langcode !== NULL) {
      $query->condition('source_langcode', $langcode);
    }
    $query->execute();
  }

  /**
   * Indexes file metadata for asset lookup.
   *
   * Avoids rehashing the file on every index pass by reusing the stored sha256
   * when the existing asset row was written at or after the file's changed
   * timestamp. The hash is computed against the local realpath rather than the
   * stream URI to keep behavior consistent in Drush/queue contexts where
   * stream wrappers can be unreliable.
   *
   * @param \Drupal\Core\Entity\EntityInterface $file
   *   The file entity to index.
   * @param int $now
   *   The current request timestamp.
   */
  private function indexAsset(EntityInterface $file, int $now): void {
    $uri = method_exists($file, 'getFileUri') ? (string) $file->getFileUri() : '';
    $file_changed = method_exists($file, 'getChangedTime') ? (int) $file->getChangedTime() : NULL;

    $existing = $this->database->rows('content_graph_asset', ['file_uuid' => (string) $file->uuid()])[0] ?? NULL;
    $reuse_hash = $existing
      && !empty($existing['sha256'])
      && $file_changed !== NULL
      && (int) $existing['updated_at'] >= $file_changed
      && (string) $existing['uri'] === $uri;

    if ($reuse_hash) {
      $sha = (string) $existing['sha256'];
    }
    else {
      $local_path = $uri !== '' ? $this->fileSystem->realpath($uri) : FALSE;
      $sha = ($local_path !== FALSE && is_readable($local_path)) ? hash_file('sha256', $local_path) : NULL;
    }

    $this->database->upsert(
          'content_graph_asset', ['file_uuid' => (string) $file->uuid()], [
            'fid' => (string) $file->id(),
            'uri' => $uri,
            'filename' => method_exists($file, 'getFilename') ? $file->getFilename() : NULL,
            'mime' => method_exists($file, 'getMimeType') ? $file->getMimeType() : NULL,
            'size' => method_exists($file, 'getSize') ? (int) $file->getSize() : NULL,
            'sha256' => $sha,
            'created_at' => $existing['created_at'] ?? $now,
            'updated_at' => $now,
          ]
      );
  }

  /**
   * Determines whether a given entity type ID belongs to a config entity.
   *
   * Result is memoized per call site instance because the indexer is invoked
   * repeatedly during a rebuild loop and entity-type-manager lookups are not
   * free under cold-cache conditions.
   *
   * @param string $entity_type_id
   *   The entity type ID to test.
   *
   * @return bool
   *   TRUE if the entity type is a config entity type.
   */
  private function isConfigEntityType(string $entity_type_id): bool {
    if ($entity_type_id === '') {
      return FALSE;
    }
    if (!array_key_exists($entity_type_id, $this->configEntityTypeCache)) {
      $definition = $this->entityTypeManager->getDefinition($entity_type_id, FALSE);
      $this->configEntityTypeCache[$entity_type_id] = $definition instanceof ConfigEntityTypeInterface;
    }
    return $this->configEntityTypeCache[$entity_type_id];
  }

  /**
   * Finds the first provider that supports an entity.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity being indexed.
   *
   * @return \Drupal\content_graph\Plugin\ContentGraphProvider\ContentGraphProviderInterface|null
   *   The matching provider, or NULL when unsupported.
   */
  private function provider(EntityInterface $entity): ?ContentGraphProviderInterface {
    foreach ($this->providers() as $provider) {
      if ($provider->supports($entity)) {
        return $provider;
      }
    }
    return NULL;
  }

  /**
   * Returns sorted provider plugins.
   *
   * @return \Drupal\content_graph\Plugin\ContentGraphProvider\ContentGraphProviderInterface[]
   *   The provider plugins.
   */
  private function providers(): array {
    if ($this->providers === NULL) {
      $this->providers = $this->providerManager->getSortedProviders();
    }
    return $this->providers;
  }

  /**
   * Gets a stable revision identifier for an entity.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity or entity revision being indexed.
   *
   * @return string|null
   *   The revision ID, or NULL for non-revisionable entities.
   */
  private function revisionId(EntityInterface $entity): ?string {
    if ($entity instanceof RevisionableInterface && $entity->getRevisionId() !== NULL) {
      return (string) $entity->getRevisionId();
    }
    return NULL;
  }

  /**
   * Determines whether an entity is its default revision.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity or entity revision being indexed.
   *
   * @return bool
   *   TRUE when the entity is not revisionable or is the default revision.
   */
  private function isDefaultRevision(EntityInterface $entity): bool {
    if ($entity instanceof RevisionableInterface) {
      return $entity->isDefaultRevision();
    }
    return TRUE;
  }

  /**
   * Gets an entity language code when available.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity being indexed.
   *
   * @return string|null
   *   The language code, or NULL for entities without language.
   */
  private function langcode(EntityInterface $entity): ?string {
    return method_exists($entity, 'language') ? $entity->language()->getId() : NULL;
  }

  /**
   * Gets a published status value when available.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity being indexed.
   *
   * @return int|null
   *   One for published, zero for unpublished, or NULL when not applicable.
   */
  private function published(EntityInterface $entity): ?int {
    if ($entity instanceof EntityPublishedInterface) {
      return (int) $entity->isPublished();
    }
    if ($entity instanceof ContentEntityInterface && $entity->hasField('status')) {
      return (int) (bool) $entity->get('status')->value;
    }
    return NULL;
  }

  /**
   * Gets a changed timestamp when available.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity being indexed.
   *
   * @return int|null
   *   The changed timestamp, or NULL when unavailable.
   */
  private function changed(EntityInterface $entity): ?int {
    if ($entity instanceof ContentEntityInterface && $entity->hasField('changed')) {
      return (int) $entity->get('changed')->value;
    }
    return NULL;
  }

  /**
   * Clears stale default revision markers for the same entity translation.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity whose default revision was indexed.
   * @param string $revision_id
   *   The revision ID that should remain marked as default.
   * @param string|null $langcode
   *   The entity language code, or NULL for entities without language.
   */
  private function markOtherRevisionsNotDefault(EntityInterface $entity, string $revision_id, ?string $langcode): void {
    $query = $this->database->connection()->update('content_graph_revision')
      ->fields(['default_revision' => 0])
      ->condition('entity_type', $entity->getEntityTypeId())
      ->condition('uuid', (string) $entity->uuid());
    if ($langcode !== NULL) {
      $query->condition('langcode', $langcode);
    }
    else {
      $query->condition('langcode', '');
    }
    $query->condition('revision_id', $revision_id, '<>');
    $query->execute();
  }

  /**
   * Builds the JSON document payload stored on content_graph_entity.
   *
   * Same shape as the ArangoDB submodule's cg_entities document so
   * downstream consumers can hit either backend with the same
   * parsing code. The `fields` block goes through the same
   * SensitiveFieldRedactor the package builder uses, so passwords
   * and other secrets never land in the projection table. NULL when the
   * payload cannot be encoded at all.
   */
  private function buildDocumentJson(
    EntityInterface $entity,
    array $normalized,
    string $contentHash,
    ?string $langcode,
  ): ?string {
    $redacted = $this->redactor->redactNormalizedPayload($normalized);
    $document = [
      'entityType' => $entity->getEntityTypeId(),
      'uuid' => (string) $entity->uuid(),
      'drupalId' => (string) $entity->id(),
      'bundle' => $entity instanceof ContentEntityInterface ? $entity->bundle() : NULL,
      'label' => mb_substr((string) $entity->label(), 0, 512),
      'langcode' => $langcode,
      'contentHash' => $contentHash,
      'fields' => $redacted['fields'] ?? [],
    ];

    // NULL rather than the empty string a failed encode cast to, which a
    // JSON column rejects.
    $json = json_encode($this->withoutNulCharacters($document), JSON_UNESCAPED_SLASHES);

    return $json === FALSE ? NULL : $json;
  }

  /**
   * Removes NUL characters from every string in a payload.
   *
   * The \u0000 escape json_encode() writes for them is rejected by
   * PostgreSQL's jsonb, so a stray NUL in one field would stop the whole
   * entity being indexed. They carry no meaning in content. Done before
   * encoding, because replacing the escape afterwards would also corrupt a
   * literal backslash followed by "u0000".
   */
  private function withoutNulCharacters(array $payload): array {
    array_walk_recursive($payload, static function (mixed &$value): void {
      if (is_string($value) && str_contains($value, "\0")) {
        $value = str_replace("\0", '', $value);
      }
    });

    return $payload;
  }

}
