<?php

declare(strict_types=1);

namespace Drupal\content_graph;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\RevisionableInterface;

/**
 * Hydrates the graph by walking live Entity API references.
 */
final readonly class GraphLiveIndexer implements GraphLiveIndexerInterface {

  /**
   * Constructs a live graph indexer.
   *
   * @param \Drupal\content_graph\GraphIndexerInterface $graphIndexer
   *   The graph indexer.
   */
  public function __construct(
    private GraphIndexerInterface $graphIndexer,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function indexDependencyClosure(EntityInterface $root, int $maxDepth = 50): array {
    $visited = [];
    $counts = [
      'indexed' => 0,
      'skipped' => 0,
    ];
    $this->walk($root, 0, $maxDepth, $visited, $counts);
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
   */
  private function walk(EntityInterface $entity, int $depth, int $maxDepth, array &$visited, array &$counts): void {
    $key = $this->key($entity);
    if (isset($visited[$key]) || $depth > $maxDepth) {
      return;
    }
    $visited[$key] = TRUE;

    if ($this->graphIndexer->supports($entity)) {
      $counts['indexed'] += $this->graphIndexer->indexKnownRevisions($entity);
    }
    else {
      $counts['skipped']++;
      return;
    }

    if (!$entity instanceof ContentEntityInterface || $depth === $maxDepth) {
      return;
    }

    foreach ($entity->getFieldDefinitions() as $field_name => $definition) {
      if (!$entity->hasField($field_name) || $definition->isComputed()) {
        continue;
      }
      $field_type = $definition->getType();
      if (in_array($field_type, ['entity_reference', 'entity_reference_revisions', 'file', 'image'], TRUE)) {
        foreach ($entity->get($field_name) as $item) {
          $target = $item->entity ?? NULL;
          if ($target instanceof EntityInterface) {
            $this->walk($target, $depth + 1, $maxDepth, $visited, $counts);
          }
        }
        continue;
      }
      if ($field_type === 'link') {
        foreach ($entity->get($field_name) as $item) {
          $target = $this->resolveLinkTarget($item->uri ?? NULL);
          if ($target instanceof EntityInterface) {
            $this->walk($target, $depth + 1, $maxDepth, $visited, $counts);
          }
        }
      }
    }
  }

  /**
   * Resolves a link field URI to the target content entity when applicable.
   *
   * Link items containing entity URIs (`entity:type/id`) are graph
   * dependencies. Anything else (http://, mailto:, internal:) is ignored.
   *
   * @param mixed $uri
   *   The link item URI value.
   *
   * @return \Drupal\Core\Entity\EntityInterface|null
   *   The referenced entity, or NULL when the URI does not resolve.
   */
  private function resolveLinkTarget(mixed $uri): ?EntityInterface {
    if (!is_string($uri) || !str_starts_with($uri, 'entity:')) {
      return NULL;
    }
    $rest = substr($uri, strlen('entity:'));
    $slash = strpos($rest, '/');
    if ($slash === FALSE) {
      return NULL;
    }
    $target_type = substr($rest, 0, $slash);
    $target_id = strtok(substr($rest, $slash + 1), '?#');
    if ($target_type === '' || $target_id === '' || $target_id === FALSE) {
      return NULL;
    }
    $entity_type_manager = \Drupal::entityTypeManager();
    if (!$entity_type_manager->hasDefinition($target_type)) {
      return NULL;
    }
    $target = $entity_type_manager->getStorage($target_type)->load($target_id);
    return $target instanceof EntityInterface ? $target : NULL;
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
