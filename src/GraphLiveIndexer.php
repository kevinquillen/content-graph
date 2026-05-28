<?php

declare(strict_types=1);

namespace Drupal\content_graph;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableInterface;

/**
 * Hydrates the graph by walking live Entity API references.
 *
 * The walker delegates target discovery to provider plugins via their
 * discoverEdges() output. That keeps the live walker in lock-step with
 * the indexer: anything a provider records as an edge in the projection
 * is also followed at live-indexing time. New field types
 * (layout_section, paragraphs, canvas) only need a provider plugin —
 * no changes here.
 */
final readonly class GraphLiveIndexer implements GraphLiveIndexerInterface {

  public function __construct(
    private GraphIndexerInterface $graphIndexer,
    private ContentGraphProviderManagerInterface $providerManager,
    private EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function indexDependencyClosure(EntityInterface $root, int $maxDepth = 50, bool $currentOnly = FALSE): array {
    $visited = [];
    $counts = [
      'indexed' => 0,
      'skipped' => 0,
    ];
    $this->walk($root, 0, $maxDepth, $visited, $counts, $currentOnly);
    return $counts;
  }

  /**
   * Walks live entity references from one entity.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity to index and inspect.
   * @param int $depth
   *   The current reference depth.
   * @param int $maxDepth
   *   The maximum reference depth.
   * @param array $visited
   *   Visited entity keys.
   * @param array $counts
   *   Mutable indexing counters.
   * @param bool $currentOnly
   *   When TRUE, only the entity's default revision is indexed.
   */
  private function walk(EntityInterface $entity, int $depth, int $maxDepth, array &$visited, array &$counts, bool $currentOnly): void {
    $key = $this->key($entity);
    if (isset($visited[$key]) || $depth > $maxDepth) {
      return;
    }
    $visited[$key] = TRUE;

    if (!$this->graphIndexer->supports($entity)) {
      $counts['skipped']++;
      return;
    }
    if ($currentOnly) {
      $this->graphIndexer->indexEntity($entity);
      $counts['indexed']++;
    }
    else {
      $counts['indexed'] += $this->graphIndexer->indexKnownRevisions($entity);
    }

    if (!$entity instanceof ContentEntityInterface || $depth === $maxDepth) {
      return;
    }

    $provider = $this->providerManager->getProviderForEntity($entity);
    if ($provider === NULL) {
      return;
    }
    foreach ($provider->discoverEdges($entity) as $edge) {
      $target = $this->loadEdgeTarget($edge);
      if ($target instanceof EntityInterface) {
        $this->walk($target, $depth + 1, $maxDepth, $visited, $counts, $currentOnly);
      }
    }
  }

  /**
   * Loads the target entity referenced by an edge row.
   */
  private function loadEdgeTarget(array $edge): ?EntityInterface {
    $targetType = (string) ($edge['target_entity_type'] ?? '');
    $targetId = (string) ($edge['target_id'] ?? '');
    if ($targetType === '' || $targetId === '' || !$this->entityTypeManager->hasDefinition($targetType)) {
      return NULL;
    }
    $entity = $this->entityTypeManager->getStorage($targetType)->load($targetId);
    return $entity instanceof EntityInterface ? $entity : NULL;
  }

  /**
   * Builds a stable live traversal key.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity being visited.
   *
   * @return string
   *   The live traversal key.
   */
  private function key(EntityInterface $entity): string {
    $parts = [
      $entity->getEntityTypeId(),
      (string) $entity->uuid(),
    ];
    if ($entity instanceof RevisionableInterface && $entity->getRevisionId() !== NULL) {
      $parts[] = (string) $entity->getRevisionId();
    }
    return implode(':', $parts);
  }

}
