<?php

declare(strict_types=1);

namespace Drupal\content_graph;

use Drupal\content_graph\Field\FieldTypeClassifier;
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
   * @param \Drupal\content_graph\Field\FieldTypeClassifier|null $classifier
   *   Optional field type classifier. NULL falls back to a hardcoded
   *   list of base reference field types — kept for backward compat
   *   with out-of-tree subclasses or tests that instantiate manually.
   *   In normal use the container injects a real instance.
   */
  public function __construct(
    private EntityTypeManagerInterface $entityTypeManager,
    private ?FieldTypeClassifier $classifier = NULL,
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
      if ($this->isReferenceField($type)) {
        // Reference-like fields are recorded as edges by providers;
        // skipping the body here prevents duplicating that data in the
        // document. The classifier catches custom field types like
        // cohesion_entity_reference_revisions that extend the standard
        // base classes.
        continue;
      }
      $values = [];
      foreach ($entity->get($field_name) as $item) {
        $value = $item->getValue();
        unset($value['format'], $value['processed']);
        $values[] = $this->canonicalizeScalars($value);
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
   * Returns TRUE when the field type is reference-like.
   *
   * Prefers the classifier (catches custom field types via class
   * inheritance) and falls back to the original hardcoded list when
   * no classifier is injected — keeps direct instantiation working
   * for tests or out-of-tree extension points.
   */
  private function isReferenceField(string $type): bool {
    if ($this->classifier !== NULL) {
      return $this->classifier->isReferenceLike($type);
    }
    return in_array($type, ['entity_reference', 'file', 'image', 'entity_reference_revisions'], TRUE);
  }

  /**
   * Renders scalars in one canonical form regardless of their PHP type.
   *
   * A field value's PHP type depends on how the entity reached memory, not
   * on its content. An entity just saved still holds native types, so
   * `status` is TRUE and `changed` is an int. The same entity loaded back
   * from MySQL holds strings, so they are "1" and "1785440563". json_encode
   * renders those differently, which means the same content hashed to two
   * different values depending on whether it had been saved or loaded.
   *
   * That is fatal for a hash whose entire job is comparing content across
   * two sites: the source hashed a freshly saved entity while the target
   * hashed a loaded one, so identical content never matched, and every
   * import was followed by a spurious conflict on the next push.
   *
   * The database representation is the canonical one, since it is what any
   * site agrees on after a load: booleans as "1" and "0", numbers as their
   * decimal strings. NULL is preserved, being distinct from "".
   *
   * @param mixed $value
   *   A field item value, possibly nested.
   *
   * @return mixed
   *   The value with every scalar leaf rendered canonically.
   */
  private function canonicalizeScalars(mixed $value): mixed {
    if (is_array($value)) {
      foreach ($value as $key => $child) {
        $value[$key] = $this->canonicalizeScalars($child);
      }
      return $value;
    }
    if (is_bool($value)) {
      return $value ? '1' : '0';
    }
    if (is_int($value) || is_float($value)) {
      return (string) $value;
    }
    return $value;
  }

  /**
   * Sorts associative arrays by key, recursively, leaving lists in order.
   *
   * Gives the payload a stable shape so two sites that built the same
   * content in a different key order still hash alike. Lists keep their
   * order because position is meaningful in field deltas.
   *
   * @param array $value
   *   The payload to sort in place.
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
