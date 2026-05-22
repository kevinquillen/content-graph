<?php

declare(strict_types=1);

namespace Drupal\content_graph\Hook;

use Drupal\content_graph\ContentGraphManagerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Queues graph updates from Drupal entity lifecycle hooks.
 */
final readonly class EntityGraphHook {

  /**
   * Constructs entity lifecycle hook handlers.
   *
   * @param \Drupal\content_graph\ContentGraphManagerInterface $contentGraphManager
   *   The content graph manager.
   */
  public function __construct(
    private ContentGraphManagerInterface $contentGraphManager,
  ) {
  }

  /**
   * Queues a newly inserted entity for graph indexing.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The inserted entity.
   */
  #[Hook('entity_insert')]
  public function entityInsert(EntityInterface $entity): void {
    $this->contentGraphManager->queueUpsert($entity);
  }

  /**
   * Queues an updated entity for graph indexing.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The updated entity.
   */
  #[Hook('entity_update')]
  public function entityUpdate(EntityInterface $entity): void {
    $this->contentGraphManager->queueUpsert($entity);
  }

  /**
   * Queues a deleted entity for graph cleanup.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The deleted entity.
   */
  #[Hook('entity_delete')]
  public function entityDelete(EntityInterface $entity): void {
    $this->contentGraphManager->queueDelete($entity);
  }

}
