<?php

declare(strict_types=1);

namespace Drupal\content_graph;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Component\Datetime\TimeInterface;
use Psr\Log\LoggerInterface;

/**
 * Coordinates queueing, direct indexing, traversal, and export previews.
 */
final class ContentGraphManager implements ContentGraphManagerInterface {

  /**
   * Whether hook-driven indexing is deferred to the queue.
   */
  private bool $deferred = FALSE;

  /**
   * Constructs a content graph manager.
   *
   * @param \Drupal\content_graph\GraphIndexerInterface $indexer
   *   The graph indexer.
   * @param \Drupal\content_graph\GraphTraversalInterface $traversal
   *   The graph traversal service.
   * @param \Drupal\Core\Queue\QueueFactory $queueFactory
   *   The queue factory.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Psr\Log\LoggerInterface $logger
   *   Channel used to report an inline indexing failure that fell back to
   *   the queue, since the entity's projection is stale until it drains.
   */
  public function __construct(
    private GraphIndexerInterface $indexer,
    private GraphTraversalInterface $traversal,
    private QueueFactory $queueFactory,
    private EntityTypeManagerInterface $entityTypeManager,
    private TimeInterface $time,
    private LoggerInterface $logger,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function queueUpsert(EntityInterface $entity): void {
    if (!$this->indexer->supports($entity)) {
      return;
    }
    $this->queueFactory->get('content_graph_index')->createItem($this->queueItem('upsert', $entity));
  }

  /**
   * {@inheritdoc}
   */
  public function setDeferred(bool $deferred): void {
    $this->deferred = $deferred;
  }

  /**
   * {@inheritdoc}
   */
  public function indexNow(EntityInterface $entity): void {
    if (!$this->indexer->supports($entity)) {
      return;
    }
    if ($this->deferred) {
      $this->queueUpsert($entity);
      return;
    }
    try {
      $this->indexer->indexEntity($entity);
    }
    catch (\Throwable $e) {
      // Never cost the editor their save. Queue it so the work is not
      // lost and cron picks it up, and log loudly, because until it is
      // picked up this entity's projection is stale and a push of it
      // would report success while shipping nothing.
      $this->logger->error('Inline graph indexing failed for @type:@uuid (@message); queued instead.', [
        '@type' => $entity->getEntityTypeId(),
        '@uuid' => (string) $entity->uuid(),
        '@message' => $e->getMessage(),
      ]);
      $this->queueUpsert($entity);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function queueDelete(EntityInterface $entity): void {
    if (!$this->indexer->supports($entity)) {
      return;
    }
    $this->queueFactory->get('content_graph_index')->createItem($this->queueItem('delete', $entity));
  }

  /**
   * {@inheritdoc}
   */
  public function indexEntity(EntityInterface $entity): void {
    $this->indexer->indexEntity($entity);
  }

  /**
   * {@inheritdoc}
   */
  public function deleteEntity(EntityInterface $entity): void {
    $this->indexer->deleteEntity($entity->getEntityTypeId(), (string) $entity->uuid());
  }

  /**
   * {@inheritdoc}
   */
  public function exportPreview(array $roots): array {
    $closure = $this->traversal->dependencyClosure($roots);
    return [
      'schema' => 'drupal-content-graph-preview/v1',
      'roots' => $this->sortArrayValues($roots),
      'entities' => $closure['entities'],
      'edges' => $closure['edges'],
      'assets' => $this->assetsForEntities($closure['entities']),
      'missing' => $closure['missing'],
      'warnings' => [],
    ];
  }

  /**
   * Builds the queue payload for an entity graph operation.
   *
   * @param string $op
   *   The operation name: upsert or delete.
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity associated with the queued operation.
   *
   * @return array
   *   The queue item payload.
   */
  private function queueItem(string $op, EntityInterface $entity): array {
    return [
      'op' => $op,
      'entity_type' => $entity->getEntityTypeId(),
      'id' => (string) $entity->id(),
      'uuid' => (string) $entity->uuid(),
      'timestamp' => $this->time->getRequestTime(),
    ];
  }

  /**
   * Builds preview asset metadata for file entities in a graph closure.
   *
   * @param array $entities
   *   Entity summary rows from traversal.
   *
   * @return array
   *   Asset preview rows sorted by file UUID.
   */
  private function assetsForEntities(array $entities): array {
    $assets = [];
    foreach ($entities as $entity) {
      if (($entity['entity_type'] ?? NULL) !== 'file' || empty($entity['uuid'])) {
        continue;
      }
      $file = $this->entityTypeManager->getStorage('file')->loadByProperties(['uuid' => $entity['uuid']]);
      if (!$file) {
        continue;
      }
      $file = reset($file);
      $assets[] = [
        'file_uuid' => $file->uuid(),
        'fid' => (string) $file->id(),
        'uri' => $file->getFileUri(),
      ];
    }
    usort($assets, fn (array $a, array $b): int => $a['file_uuid'] <=> $b['file_uuid']);
    return $assets;
  }

  /**
   * Sorts root-like arrays by entity type and UUID.
   *
   * @param array $values
   *   Arrays containing entity_type and uuid keys.
   *
   * @return array
   *   The sorted values.
   */
  private function sortArrayValues(array $values): array {
    usort($values, fn (array $a, array $b): int => (($a['entity_type'] ?? '') . ':' . ($a['uuid'] ?? '')) <=> (($b['entity_type'] ?? '') . ':' . ($b['uuid'] ?? '')));
    return $values;
  }

}
