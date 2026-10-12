<?php

declare(strict_types=1);

namespace Drupal\content_graph\Access;

use Drupal\content_graph\Field\FieldTypeClassifier;
use Drupal\content_graph\GraphDatabaseInterface;
use Drupal\content_graph\SensitiveFieldRedactor;
use Drupal\content_graph\TrashAwareLoader;
use Drupal\Core\Access\AccessibleInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Access\RefinableDependentAccessInterface;
use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Filters a graph closure to only what the caller can see.
 *
 * Shared by the Content Graph API and the admin graph previews, so every
 * surface that shows projection data to a person applies the same rules.
 *
 * Information disclosure boundary: when an entity fails access, BOTH
 * its row AND every edge that references it are removed. The
 * filtered response carries `redacted_count` so the consumer knows
 * the response is filtered, but never names the redacted entities —
 * doing so would leak the existence of restricted content.
 *
 * Access is enforced at three levels, because entity access alone is not
 * enough once field values travel:
 *
 * - **Entity.** An entity the caller cannot view is dropped entirely.
 * - **Field.** With `$includeFields`, each field is checked separately and
 *   omitted when denied, since a viewable entity can still carry fields
 *   the caller may not read.
 * - **Edge.** Reference fields are not part of an entity's field payload;
 *   they live in the edge table. So an edge is additionally checked
 *   against field access on the field that produced it, otherwise a
 *   restricted reference field would still disclose its targets.
 *
 * Cacheability is collected rather than assumed. Drupal's access results
 * are themselves cacheability metadata, so asking for them as objects and
 * bubbling them into the caller's metadata yields exactly the contexts the
 * decisions varied on: `user.permissions` for role-based access, `user`
 * for owner-based, `user.node_grants` where node access applies. Nothing
 * here needs to know the site's access model in advance, and a response
 * built from this metadata varies neither more nor less than it must.
 *
 * Entities are loaded in one query per entity type rather than one per
 * entity, and both the loaded entities and their access results are
 * memoized for the request, since a closure walk revisits the same entity
 * through many different edges.
 */
final class GraphAccessWrapper {

  /**
   * Most entities held in the request-scoped memo before it is dropped.
   *
   * The memo exists because a closure walk revisits the same entity
   * through many edges, and that reuse is all within one request. This
   * service is a singleton, though, so a long-running caller such as a
   * Drush command looping over thousands of roots would otherwise pin
   * every entity it ever touched in memory. Clearing wholesale at the
   * limit is crude but bounded, and the reuse it protects is short-lived
   * enough that losing it costs a reload rather than correctness.
   */
  private const MAX_MEMO_ENTRIES = 5000;

  /**
   * How many uuids are looked up in one query.
   */
  private const UUID_LOAD_CHUNK = 200;

  /**
   * Memo of access results, keyed by account then "type:uuid:langcode".
   *
   * Stores the result object rather than a boolean so its cacheability can
   * be re-bubbled on each hit. Language is part of the key because
   * translations are separately access-controlled once content_translation
   * is involved.
   *
   * @var array<int, array<string, \Drupal\Core\Access\AccessResultInterface>>
   */
  private array $accessCache = [];

  /**
   * Memo of loaded entities, keyed by "entity_type:uuid".
   *
   * A miss is stored as NULL so a deleted entity is not looked up twice.
   *
   * @var array<string, \Drupal\Core\Entity\EntityInterface|null>
   */
  private array $entityCache = [];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly FieldTypeClassifier $fieldTypeClassifier,
    private readonly SensitiveFieldRedactor $redactor,
    private readonly TrashAwareLoader $loader,
    private readonly GraphDatabaseInterface $graphDatabase,
  ) {
  }

  /**
   * Drops the request-scoped memos.
   *
   * Call between iterations of a long-running process. A single HTTP
   * request never needs this; the service is rebuilt per request.
   */
  public function reset(): void {
    $this->accessCache = [];
    $this->entityCache = [];
  }

  /**
   * Returns whether the caller has bypass-all-content-graph privilege.
   */
  public function hasBypass(AccountInterface $account): bool {
    return $account->hasPermission('view all content graph entities');
  }

  /**
   * Returns whether the account may view one entity.
   *
   * The single-entity form of the check filterClosure() applies per row,
   * including the bypass and the access-dependency resolution, for callers
   * that start from a loaded entity rather than projection rows.
   */
  public function canViewEntity(
    EntityInterface $entity,
    AccountInterface $account,
    ?RefinableCacheableDependencyInterface $cacheability = NULL,
  ): bool {
    if ($this->hasBypass($account)) {
      $cacheability?->addCacheContexts(['user.permissions']);
      return TRUE;
    }

    $row = [
      'entity_type' => $entity->getEntityTypeId(),
      'uuid' => (string) $entity->uuid(),
      'langcode' => $entity->language()->getId(),
    ];

    return $this->canView($row, $entity, $account, $cacheability);
  }

  /**
   * Returns whether the account may view one field of an entity.
   *
   * Entity access is not implied: callers check the entity first. A field
   * the entity does not have is reported as not viewable, so a caller
   * cannot use this to learn which fields a bundle carries.
   */
  public function canViewField(
    ContentEntityInterface $entity,
    string $fieldName,
    AccountInterface $account,
    ?RefinableCacheableDependencyInterface $cacheability = NULL,
  ): bool {
    if (!$entity->hasField($fieldName)) {
      return FALSE;
    }

    if ($this->hasBypass($account)) {
      $cacheability?->addCacheContexts(['user.permissions']);
      return TRUE;
    }

    $result = $entity->get($fieldName)->access('view', $account, TRUE);
    if ($cacheability !== NULL && $result instanceof AccessResultInterface) {
      $cacheability->addCacheableDependency($result);
    }

    return !$result instanceof AccessResultInterface || $result->isAllowed();
  }

  /**
   * Filters a closure result to the rows the account may view.
   *
   * @param array{entities: list<array>, edges: list<array>, missing: list<array>, cycles: list<array>} $closure
   *   The raw dependency closure to filter.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account whose view access is checked against each entity.
   * @param \Drupal\Core\Cache\RefinableCacheableDependencyInterface|null $cacheability
   *   Collects the cacheability of every access decision made here, plus
   *   the entities themselves so a change to any of them invalidates. Pass
   *   the object that will be attached to the response.
   * @param bool $includeFields
   *   When TRUE, each visible row gains a `fields` map read from the live
   *   entity and filtered by field access, and a `redacted_field_count`.
   *   Off by default: the entities are loaded either way, so this costs
   *   only response size, but a large closure's field payload is not
   *   something to send unasked.
   * @param list<string>|null $fieldNames
   *   Restricts the payload to these field names. NULL means every
   *   readable field, which is the over-fetching case: a caller wanting
   *   two fields should not be sent forty. Narrowing also avoids running
   *   an access check per unwanted field. A name that does not exist is
   *   simply absent rather than an error, so the API never confirms which
   *   fields a bundle has.
   * @param list<array{entity_type: string, uuid: string}>|null $roots
   *   The roots the closure was walked from. When given, rows no longer
   *   reachable from a root through what survived filtering are dropped
   *   too, and counted as redacted. Without this, an entity reachable only
   *   through a hidden one, or only through a field the caller may not
   *   read, stayed in the result as a disconnected row, which disclosed the
   *   relationship the filtering had just removed.
   *
   * @return array{
   *   entities: list<array>,
   *   edges: list<array>,
   *   missing: list<array>,
   *   cycles: list<array>,
   *   redacted_count: int,
   *   }
   */
  public function filterClosure(
    array $closure,
    AccountInterface $account,
    ?RefinableCacheableDependencyInterface $cacheability = NULL,
    bool $includeFields = FALSE,
    ?array $fieldNames = NULL,
    ?array $roots = NULL,
  ): array {
    $rows = $closure['entities'] ?? [];
    // One query per entity type rather than one per entity. Populates the
    // memo that every access check and field read below then hits.
    $this->preloadEntities($rows);

    $bypass = $this->hasBypass($account);
    if ($bypass && $cacheability !== NULL) {
      // Even a bypassing caller's response varies on that permission.
      $cacheability->addCacheContexts(['user.permissions']);
    }

    $visible = [];
    $redacted = 0;
    foreach ($rows as $row) {
      $key = $this->rowKey($row);
      $entity = $this->translationFor($this->entityCache[$key] ?? NULL, $row);
      if ($cacheability !== NULL && $entity instanceof EntityInterface) {
        $cacheability->addCacheableDependency($entity);
      }
      if (!$bypass && !$this->canView($row, $entity, $account, $cacheability)) {
        $redacted++;
        continue;
      }
      // A projection row read straight from content_graph_entity carries
      // the stored document, which holds every field value filtered only by
      // the sensitive-field denylist. Field values leave through the
      // access-checked `fields` map below or not at all.
      unset($row['document']);
      if ($includeFields && $entity instanceof ContentEntityInterface) {
        $row += $this->readableFields($entity, $account, $bypass, $cacheability, $fieldNames);
      }
      $visible[$key] = $row;
    }

    $filteredEdges = [];
    foreach ($closure['edges'] ?? [] as $edge) {
      $sourceKey = $this->edgeEndKey($edge, 'source');
      $targetKey = $this->edgeEndKey($edge, 'target');
      if (!isset($visible[$sourceKey]) || !isset($visible[$targetKey])) {
        continue;
      }
      if (!$bypass && !$this->canViewEdgeField($sourceKey, $edge, $account, $cacheability)) {
        continue;
      }
      $filteredEdges[] = $edge;
    }

    if ($roots !== NULL && !$bypass) {
      $reachable = $this->reachableFrom($roots, $visible, $filteredEdges);
      $redacted += count($visible) - count($reachable);
      $visible = $reachable;
      $filteredEdges = array_values(array_filter(
        $filteredEdges,
        fn (array $edge): bool => isset($visible[$this->edgeEndKey($edge, 'source')]),
      ));
    }

    return [
      'entities' => array_values($visible),
      'edges' => $filteredEdges,
      // Missing/cycles describe upstream graph weirdness, not access. Keep
      // them but only emit entries reached through visible entities.
      'missing' => array_values(array_filter(
        $closure['missing'] ?? [],
        fn (array $m): bool => $this->missingIsDisclosable($m, $visible),
      )),
      'cycles' => $closure['cycles'] ?? [],
      'redacted_count' => $redacted,
    ];
  }

  /**
   * Returns the visible rows reachable from a root over the given edges.
   *
   * @param list<array{entity_type: string, uuid: string}> $roots
   *   The closure's roots.
   * @param array<string, array> $visible
   *   Rows that passed access, keyed by "entity_type:uuid".
   * @param list<array> $edges
   *   Edges that passed access.
   *
   * @return array<string, array>
   *   The subset of $visible a root can reach.
   */
  private function reachableFrom(array $roots, array $visible, array $edges): array {
    $adjacent = [];
    foreach ($edges as $edge) {
      $adjacent[$this->edgeEndKey($edge, 'source')][] = $this->edgeEndKey($edge, 'target');
    }

    $queue = [];
    foreach ($roots as $root) {
      $key = $this->rowKey($root);
      if (isset($visible[$key])) {
        $queue[] = $key;
      }
    }

    $reached = [];
    while ($queue !== []) {
      $key = array_shift($queue);
      if (isset($reached[$key])) {
        continue;
      }
      $reached[$key] = $visible[$key];
      foreach ($adjacent[$key] ?? [] as $next) {
        if (isset($visible[$next]) && !isset($reached[$next])) {
          $queue[] = $next;
        }
      }
    }

    return $reached;
  }

  /**
   * Builds the "entity_type:uuid" key for one end of an edge.
   *
   * @param array $edge
   *   The edge row.
   * @param string $end
   *   Either 'source' or 'target'.
   */
  private function edgeEndKey(array $edge, string $end): string {
    return (string) ($edge[$end . '_entity_type'] ?? '') . ':' . (string) ($edge[$end . '_uuid'] ?? '');
  }

  /**
   * Returns whether a missing-dependency entry may be shown.
   *
   * The traversal's entries carry a `path` naming every entity the walk
   * passed through to reach the missing one. Checking only a source left
   * that path unfiltered, so an entry reached through a hidden entity still
   * disclosed the hidden entity's UUID and what it points at. Every
   * referrer on the path has to be visible; the last step is the missing
   * target itself and is skipped.
   *
   * @param array $missing
   *   One missing-dependency entry.
   * @param array<string, array> $visible
   *   Visible rows keyed by "entity_type:uuid".
   */
  private function missingIsDisclosable(array $missing, array $visible): bool {
    $source = ($missing['source_entity_type'] ?? '') . ':' . ($missing['source_uuid'] ?? '');
    if ($source !== ':' && !isset($visible[$source])) {
      return FALSE;
    }

    $path = is_array($missing['path'] ?? NULL) ? $missing['path'] : [];
    array_pop($path);
    foreach ($path as $step) {
      [$type, $uuid] = array_pad(explode(':', (string) $step, 3), 2, '');
      if (!isset($visible[$type . ':' . $uuid])) {
        return FALSE;
      }
    }

    return TRUE;
  }

  /**
   * Loads every entity named by the rows, one query per entity type.
   *
   * Replaces a per-entity loadByProperties() call, which made a closure of
   * N entities cost N queries. Already-memoized keys are skipped, so the
   * second filterClosure() call in a request loads nothing.
   *
   * @param list<array> $rows
   *   Projection rows carrying entity_type and uuid.
   */
  private function preloadEntities(array $rows): void {
    if (count($this->entityCache) > self::MAX_MEMO_ENTRIES) {
      $this->reset();
    }
    $wanted = [];
    foreach ($rows as $row) {
      $key = $this->rowKey($row);
      if (array_key_exists($key, $this->entityCache)) {
        continue;
      }
      $entityType = (string) ($row['entity_type'] ?? '');
      $uuid = (string) ($row['uuid'] ?? '');
      if ($entityType === '' || $uuid === '' || !$this->entityTypeManager->hasDefinition($entityType)) {
        $this->entityCache[$key] = NULL;
        continue;
      }
      $wanted[$entityType][$uuid] = $uuid;
    }

    foreach ($wanted as $entityType => $uuids) {
      // Seed misses first, so a uuid with no matching entity is memoized
      // as NULL rather than being looked up again on the next call.
      foreach ($uuids as $uuid) {
        $this->entityCache[$entityType . ':' . $uuid] = NULL;
      }
      // Chunked because this becomes an IN clause: a closure at the API's
      // ceiling would otherwise produce a single condition listing every
      // uuid at once, which some databases refuse outright and none enjoy.
      //
      // Via the trash-aware loader, so a soft-deleted entity resolves
      // rather than being reported as redacted. It exists, and whether the
      // caller may see it is an access question this class already answers
      // separately.
      foreach (array_chunk(array_values($uuids), self::UUID_LOAD_CHUNK) as $chunk) {
        foreach ($this->loader->loadByUuids($entityType, $chunk) as $uuid => $entity) {
          $this->entityCache[$entityType . ':' . $uuid] = $entity;
        }
      }
    }
  }

  /**
   * Returns the translation the projection row names.
   *
   * The projection holds one row per language while an entity loads in its
   * default translation, so reading fields straight off the loaded object
   * returned the default language's values for every row. A row describing
   * the German translation reported English content.
   *
   * Falls back to the entity as loaded when the row names no language or
   * that translation has since been removed, which is right: the row is
   * stale in that case and the default translation is the only truthful
   * answer available.
   *
   * @param \Drupal\Core\Entity\EntityInterface|null $entity
   *   The loaded entity, or NULL when it no longer exists.
   * @param array $row
   *   The projection row, whose langcode selects the translation.
   *
   * @return \Drupal\Core\Entity\EntityInterface|null
   *   The requested translation, or the entity unchanged.
   */
  private function translationFor(?EntityInterface $entity, array $row): ?EntityInterface {
    $langcode = (string) ($row['langcode'] ?? '');
    if ($langcode === '' || !$entity instanceof ContentEntityInterface) {
      return $entity;
    }
    return $entity->hasTranslation($langcode) ? $entity->getTranslation($langcode) : $entity;
  }

  /**
   * Returns whether $account can view the entity referenced by the row.
   *
   * Bubbles the access result's own cacheability, which is what makes a
   * response built from this vary correctly without anyone declaring the
   * contexts by hand.
   *
   * Checked against the resolved translation rather than the default one,
   * because content_translation grants view access per language, so the
   * two can genuinely differ.
   *
   * @param array $row
   *   The projection row under consideration.
   * @param \Drupal\Core\Entity\EntityInterface|null $entity
   *   The resolved translation, or NULL when the entity is gone.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account to check.
   * @param \Drupal\Core\Cache\RefinableCacheableDependencyInterface|null $cacheability
   *   Collects the decision's cacheability.
   *
   * @return bool
   *   TRUE when the account may view it.
   */
  private function canView(
    array $row,
    ?EntityInterface $entity,
    AccountInterface $account,
    ?RefinableCacheableDependencyInterface $cacheability,
  ): bool {
    $key = $this->rowKey($row) . ':' . (string) ($row['langcode'] ?? '');
    $accountId = (int) $account->id();
    $result = $this->accessCache[$accountId][$key] ?? NULL;
    if ($result === NULL) {
      $result = $entity instanceof EntityInterface
        ? $this->entityAccess($entity, $account)
        : $this->missingEntityResult((string) ($row['entity_type'] ?? ''));
      $this->accessCache[$accountId][$key] = $result;
    }
    if ($cacheability !== NULL) {
      $cacheability->addCacheableDependency($result);
    }
    return $result->isAllowed();
  }

  /**
   * Checks view access, giving a dependent entity its parent's access.
   *
   * A non-reusable block_content entity, which is what a Layout Builder
   * inline block is, has no view access of its own: core forbids it unless
   * an access dependency is set or a subscriber supplies one, which Layout
   * Builder does only for blocks its usage table knows about. Otherwise,
   * loaded on its own as it is here, the block was forbidden to everyone
   * without the bypass and disappeared from every filtered closure. The
   * projection records what embeds it, so on a denial the first entity
   * with an edge to it becomes the dependency and access is asked again.
   * Only a denial triggers this, which keeps it from narrowing access for
   * an entity type whose handler would otherwise have allowed it.
   */
  private function entityAccess(EntityInterface $entity, AccountInterface $account): AccessResultInterface {
    $result = $entity->access('view', $account, TRUE);
    if ($result->isAllowed() || !$entity instanceof RefinableDependentAccessInterface || $entity->getAccessDependency() !== NULL) {
      return $result;
    }

    $parent = $this->embeddingEntity($entity);
    if ($parent === NULL) {
      return $result;
    }

    // The handler memoizes per entity, and would answer the retry with the
    // denial it just gave.
    $entity->setAccessDependency($parent);
    $this->entityTypeManager->getAccessControlHandler($entity->getEntityTypeId())->resetCache();

    return $entity->access('view', $account, TRUE);
  }

  /**
   * Returns the first entity the projection says references this one.
   */
  private function embeddingEntity(EntityInterface $entity): ?AccessibleInterface {
    $edges = $this->graphDatabase->rows('content_graph_edge', [
      'target_entity_type' => $entity->getEntityTypeId(),
      'target_uuid' => (string) $entity->uuid(),
    ]);
    foreach ($edges as $edge) {
      $sourceType = (string) ($edge['source_entity_type'] ?? '');
      if ($sourceType === '' || !$this->entityTypeManager->hasDefinition($sourceType)) {
        continue;
      }
      $source = $this->loader->loadByUuid($sourceType, (string) ($edge['source_uuid'] ?? ''));
      if ($source instanceof AccessibleInterface) {
        return $source;
      }
    }

    return NULL;
  }

  /**
   * Builds the access result for a row whose entity no longer exists.
   *
   * Forbidden, but tagged with the entity type's list cache tags rather
   * than left permanently cacheable, so a response is not pinned to a
   * "does not exist" answer once one is created. Using max-age zero here
   * instead would make any closure containing a stale row uncacheable,
   * which is a heavy price for an ordinary condition.
   */
  private function missingEntityResult(string $entityTypeId): AccessResultInterface {
    $result = AccessResult::forbidden('No such entity.');
    if ($entityTypeId !== '' && $this->entityTypeManager->hasDefinition($entityTypeId)) {
      $result->addCacheTags($this->entityTypeManager->getDefinition($entityTypeId)->getListCacheTags());
    }
    return $result;
  }

  /**
   * Returns whether the field that produced an edge is readable.
   *
   * Reference fields never appear in an entity's field payload because
   * they are represented as edges, so without this a field the caller may
   * not read would still disclose everything it points at.
   *
   * An edge whose field_name does not exist on the source is allowed:
   * providers synthesize names for references discovered inside blobs and
   * rich text, and those are derived from content the caller can already
   * see, entity access having passed.
   */
  private function canViewEdgeField(
    string $sourceKey,
    array $edge,
    AccountInterface $account,
    ?RefinableCacheableDependencyInterface $cacheability,
  ): bool {
    $entity = $this->entityCache[$sourceKey] ?? NULL;
    $fieldName = (string) ($edge['field_name'] ?? '');
    if ($fieldName === '' || !$entity instanceof ContentEntityInterface || !$entity->hasField($fieldName)) {
      return TRUE;
    }
    $result = $entity->get($fieldName)->access('view', $account, TRUE);
    if ($cacheability !== NULL && $result instanceof AccessResultInterface) {
      $cacheability->addCacheableDependency($result);
    }
    return !$result instanceof AccessResultInterface || $result->isAllowed();
  }

  /**
   * Reads the field values of an entity the caller may see.
   *
   * Reference-like fields are skipped because they are already carried as
   * edges; emitting them here would duplicate the graph inside the rows.
   * Computed fields are skipped for the same reason the projection skips
   * them: they are derived, not stored.
   *
   * Values are returned as stored, unlike the projection's normalized
   * form, which drops keys such as `format` for hash stability. A consumer
   * rendering a formatted field needs that key, and nothing here is
   * hashed.
   *
   * The sensitive-field denylist still applies on top of access. It is a
   * floor for values that must never leave the site for any caller, which
   * is a different question from whether this caller may read the field.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The already access-cleared entity to read.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account each field is checked against.
   * @param bool $bypass
   *   TRUE when the caller holds the bypass permission, in which case
   *   field access is skipped. The denylist below still applies.
   * @param \Drupal\Core\Cache\RefinableCacheableDependencyInterface|null $cacheability
   *   Collects the cacheability of each field access decision.
   * @param list<string>|null $only
   *   Restricts output to these field names, or NULL for all readable
   *   ones. Applied before the access check, so narrowing saves the check
   *   as well as the bytes.
   *
   * @return array{fields: array<string, array{type: string, values: list<mixed>}>, redacted_field_count: int}
   *   The readable fields and how many were withheld.
   */
  private function readableFields(
    ContentEntityInterface $entity,
    AccountInterface $account,
    bool $bypass,
    ?RefinableCacheableDependencyInterface $cacheability,
    ?array $only = NULL,
  ): array {
    $fields = [];
    $withheld = 0;
    foreach ($entity->getFieldDefinitions() as $fieldName => $definition) {
      if (!$entity->hasField($fieldName) || $definition->isComputed()) {
        continue;
      }
      if ($only !== NULL && !in_array($fieldName, $only, TRUE)) {
        // Not asked for, so not counted as withheld either: it was not
        // hidden from this caller, it was simply not requested.
        continue;
      }
      if ($this->fieldTypeClassifier->isReferenceLike($definition->getType())) {
        continue;
      }
      if (!$bypass) {
        $result = $entity->get($fieldName)->access('view', $account, TRUE);
        if ($cacheability !== NULL && $result instanceof AccessResultInterface) {
          $cacheability->addCacheableDependency($result);
        }
        if ($result instanceof AccessResultInterface && !$result->isAllowed()) {
          $withheld++;
          continue;
        }
      }
      $values = [];
      foreach ($entity->get($fieldName) as $item) {
        $values[] = $item->getValue();
      }
      $fields[$fieldName] = [
        'type' => $definition->getType(),
        'values' => $values,
      ];
    }

    $redacted = $this->redactor->redactNormalizedPayload(['fields' => $fields]);
    return [
      'fields' => $redacted['fields'] ?? $fields,
      'redacted_field_count' => $withheld,
    ];
  }

  /**
   * Builds the memo key for a projection row.
   */
  private function rowKey(array $row): string {
    return (string) ($row['entity_type'] ?? '') . ':' . (string) ($row['uuid'] ?? '');
  }

}
