<?php

declare(strict_types=1);

namespace Drupal\content_graph\Hook;

use Drupal\content_graph\ContentGraphManagerInterface;
use Drupal\content_graph\Import\Async\AsyncImportRetentionService;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Entity lifecycle and cron hooks for Content Graph.
 *
 * Indexing runs inline rather than through the queue. The projection is
 * what the planner compares to decide whether anything changed, so an
 * index that lags its content does not fail loudly: a push reports success
 * while shipping nothing, because the package carries the new values but
 * advertises the stale hash and the destination agrees they match.
 *
 * Whether an entity is graphed at all is decided by
 * GraphIndexerInterface::supports(), which honours the entity type and
 * bundle configuration. Every path into the projection funnels through it,
 * so these hooks do not repeat that check.
 */
final class ContentGraphHooks {

  public function __construct(
    private readonly ContentGraphManagerInterface $manager,
    private readonly AsyncImportRetentionService $retention,
  ) {
  }

  /**
   * Implements hook_entity_insert().
   */
  #[Hook('entity_insert')]
  public function entityInsert(EntityInterface $entity): void {
    $this->manager->indexNow($entity);
  }

  /**
   * Implements hook_entity_update().
   */
  #[Hook('entity_update')]
  public function entityUpdate(EntityInterface $entity): void {
    $this->manager->indexNow($entity);
  }

  /**
   * Implements hook_entity_delete().
   *
   * Queued rather than inline. Unlike an upsert, a deletion carries no
   * hash the next push depends on, and the entity is already gone by the
   * time this runs, so there is nothing to read late.
   */
  #[Hook('entity_delete')]
  public function entityDelete(EntityInterface $entity): void {
    $this->manager->queueDelete($entity);
  }

  /**
   * Implements hook_cron().
   *
   * Runs the async import retention pass: marks stuck-processing jobs as
   * failed, which is worker-crash recovery, and purges terminal jobs past
   * the configured retention window. Both deletions are best-effort
   * against the parked-zip filesystem; the database is the source of
   * truth.
   */
  #[Hook('cron')]
  public function cron(): void {
    $this->retention->run();
  }

}
