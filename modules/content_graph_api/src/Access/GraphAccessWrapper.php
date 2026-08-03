<?php

declare(strict_types=1);

namespace Drupal\content_graph_api\Access;

use Drupal\content_graph\Field\FieldTypeClassifier;
use Drupal\content_graph\SensitiveFieldRedactor;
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
   * Memo of access results, keyed by account then "entity_type:uuid".
   *
   * Stores the result object rather than a boolean so its cacheability can
   * be re-bubbled on each hit.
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
  ) {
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
      $entity = $this->entityCache[$key] ?? NULL;
      if ($cacheability !== NULL && $entity instanceof EntityInterface) {
        $cacheability->addCacheableDependency($entity);
      }
      if (!$bypass && !$this->canView($row, $account, $cacheability)) {
        $redacted++;
        continue;
      }
      if ($includeFields && $entity instanceof ContentEntityInterface) {
        $row += $this->readableFields($entity, $account, $bypass, $cacheability);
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
      $matches = $this->entityTypeManager->getStorage($entityType)
        ->loadByProperties(['uuid' => array_values($uuids)]);
      foreach ($matches as $entity) {
        $this->entityCache[$entityType . ':' . $entity->uuid()] = $entity;
      }
    }
  }

  /**
   * Returns whether $account can view the entity referenced by the row.
   *
   * Bubbles the access result's own cacheability, which is what makes a
   * response built from this vary correctly without anyone declaring the
   * contexts by hand.
   */
  private function canView(array $row, AccountInterface $account, ?RefinableCacheableDependencyInterface $cacheability): bool {
    $key = $this->rowKey($row);
    $accountId = (int) $account->id();
    $result = $this->accessCache[$accountId][$key] ?? NULL;
    if ($result === NULL) {
      $entity = $this->entityCache[$key] ?? NULL;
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
   * @return array{fields: array<string, array{type: string, values: list<mixed>}>, redacted_field_count: int}
   *   The readable fields and how many were withheld.
   */
  private function readableFields(
    ContentEntityInterface $entity,
    AccountInterface $account,
    bool $bypass,
    ?RefinableCacheableDependencyInterface $cacheability,
  ): array {
    $fields = [];
    $withheld = 0;
    foreach ($entity->getFieldDefinitions() as $fieldName => $definition) {
      if (!$entity->hasField($fieldName) || $definition->isComputed()) {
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
