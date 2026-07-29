<?php

declare(strict_types=1);

namespace Drupal\content_graph_api\Access;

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
 * Per-request memoization avoids redundant access checks; closure
 * walks revisit the same entity many times via different edges.
 */
final class GraphAccessWrapper {

  /**
   * Memo: account_id -> entity_type -> uuid -> visible bool.
   *
   * @var array<int, array<string, array<string, bool>>>
   */
  private array $cache = [];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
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
   *
   * @return array{
   *   entities: list<array>,
   *   edges: list<array>,
   *   missing: list<array>,
   *   cycles: list<array>,
   *   redacted_count: int,
   *   }
   */
  public function filterClosure(array $closure, AccountInterface $account): array {
    if ($this->hasBypass($account)) {
      return $closure + ['redacted_count' => 0];
    }
    $visible = [];
    $redacted = 0;
    foreach ($closure['entities'] ?? [] as $row) {
      $key = (string) ($row['entity_type'] ?? '') . ':' . (string) ($row['uuid'] ?? '');
      if ($this->canViewByKey($row, $account)) {
        $visible[$key] = $row;
      }
      else {
        $redacted++;
      }
    }
    $filteredEdges = [];
    foreach ($closure['edges'] ?? [] as $edge) {
      $sourceKey = (string) ($edge['source_entity_type'] ?? '') . ':' . (string) ($edge['source_uuid'] ?? '');
      $targetKey = (string) ($edge['target_entity_type'] ?? '') . ':' . (string) ($edge['target_uuid'] ?? '');
      if (isset($visible[$sourceKey]) && isset($visible[$targetKey])) {
        $filteredEdges[] = $edge;
      }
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
   * Returns whether $account can view the entity referenced by the row.
   */
  private function canViewByKey(array $row, AccountInterface $account): bool {
    $entityType = (string) ($row['entity_type'] ?? '');
    $uuid = (string) ($row['uuid'] ?? '');
    if ($entityType === '' || $uuid === '') {
      return FALSE;
    }
    $accountId = (int) $account->id();
    if (isset($this->cache[$accountId][$entityType][$uuid])) {
      return $this->cache[$accountId][$entityType][$uuid];
    }
    $visible = $this->resolveAccess($entityType, $uuid, $account);
    $this->cache[$accountId][$entityType][$uuid] = $visible;
    return $visible;
  }

  /**
   * Loads the entity and asks Drupal whether the account can view it.
   */
  private function resolveAccess(string $entityType, string $uuid, AccountInterface $account): bool {
    if (!$this->entityTypeManager->hasDefinition($entityType)) {
      return FALSE;
    }
    $matches = $this->entityTypeManager->getStorage($entityType)->loadByProperties(['uuid' => $uuid]);
    $entity = reset($matches);
    if (!$entity instanceof EntityInterface) {
      return FALSE;
    }
    return $entity->access('view', $account);
  }

}
