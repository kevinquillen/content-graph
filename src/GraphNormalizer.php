<?php

declare(strict_types=1);

namespace Drupal\content_graph;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Normalizes content entities into deterministic hashable payloads.
 */
final readonly class GraphNormalizer {

  /**
   * Constructs a graph normalizer.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   */
  public function __construct(
    private EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * Normalizes scalar and metadata values for an entity.
   *
   * Reference fields are excluded because providers record those as graph
   * edges. The returned payload is sorted recursively so equivalent content
   * always produces the same hash.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity to normalize.
   *
   * @return array
   *   A deterministic scalar payload.
   */
  public function normalize(EntityInterface $entity): array {
    $payload = [
      'entity_type' => $entity->getEntityTypeId(),
      'bundle' => $entity instanceof ContentEntityInterface ? $entity->bundle() : NULL,
      'uuid' => $entity->uuid(),
      'id' => (string) $entity->id(),
      'langcode' => method_exists($entity, 'language') ? $entity->language()->getId() : NULL,
      'label' => $entity->label(),
      'fields' => [],
    ];

    if (!$entity instanceof ContentEntityInterface) {
      $this->sortRecursive($payload);
      return $payload;
    }

    foreach ($entity->getFieldDefinitions() as $field_name => $definition) {
      if (!$entity->hasField($field_name) || $definition->isComputed()) {
        continue;
      }
      $type = $definition->getType();
      if (in_array($type, ['entity_reference', 'file', 'image', 'entity_reference_revisions'], TRUE)) {
        continue;
      }
      $values = [];
      foreach ($entity->get($field_name) as $item) {
        $value = $item->getValue();
        unset($value['format'], $value['processed']);
        $values[] = $value;
      }
      $payload['fields'][$field_name] = [
        'type' => $type,
        'values' => $values,
      ];
    }

    $this->sortRecursive($payload);
    return $payload;
  }

  /**
   * Hashes a normalized payload.
   *
   * @param array $payload
   *   The normalized entity payload.
   *
   * @return string
   *   A SHA-256 hash of the sorted JSON payload.
   */
  public function hash(array $payload): string {
    $this->sortRecursive($payload);
    return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
  }

  /**
   * Recursively sorts associative arrays by key.
   *
   * @param array $value
   *   The array to sort in place.
   */
  private function sortRecursive(array &$value): void {
    foreach ($value as &$child) {
      if (is_array($child)) {
        $this->sortRecursive($child);
      }
    }
    if (!array_is_list($value)) {
      ksort($value);
    }
  }

}
