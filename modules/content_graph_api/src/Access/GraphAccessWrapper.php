<?php

declare(strict_types=1);

namespace Drupal\content_graph_api\Access;

use Drupal\content_graph\Field\FieldTypeClassifier;
use Drupal\content_graph\SensitiveFieldRedactor;
use Drupal\content_graph\TrashAwareLoader;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Filters a graph closure to only what the caller can see.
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
      if ($includeFields && $entity instanceof ContentEntityInterface) {
        $row += $this->readableFields($entity, $account, $bypass, $cacheability, $fieldNames);
      }
      $visible[$key] = $row;
    }

    $filteredEdges = [];
    foreach ($closure['edges'] ?? [] as $edge) {
      $sourceKey = (string) ($edge['source_entity_type'] ?? '') . ':' . (string) ($edge['source_uuid'] ?? '');
      $targetKey = (string) ($edge['target_entity_type'] ?? '') . ':' . (string) ($edge['target_uuid'] ?? '');
      if (!isset($visible[$sourceKey]) || !isset($visible[$targetKey])) {
        continue;
      }
      if (!$bypass && !$this->canViewEdgeField($sourceKey, $edge, $account, $cacheability)) {
        continue;
      }
      $filteredEdges[] = $edge;
    }

    return [
      'entities' => array_values($visible),
      'edges' => $filteredEdges,
      // Missing/cycles describe upstream graph weirdness, not access. Keep
      // them but only emit entries whose source is still visible.
      'missing' => array_values(array_filter(
        $closure['missing'] ?? [],
        function (array $m) use ($visible): bool {
          $source = ($m['source_entity_type'] ?? '') . ':' . ($m['source_uuid'] ?? '');
          return $source === ':' || isset($visible[$source]);
        },
      )),
      'cycles' => $closure['cycles'] ?? [],
      'redacted_count' => $redacted,
    ];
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
        ? $entity->access('view', $account, TRUE)
        : $this->missingEntityResult((string) ($row['entity_type'] ?? ''));
      $this->accessCache[$accountId][$key] = $result;
    }
    if ($cacheability !== NULL) {
      $cacheability->addCacheableDependency($result);
    }
    return $result->isAllowed();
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
