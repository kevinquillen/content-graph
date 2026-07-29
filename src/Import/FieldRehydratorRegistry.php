<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

/**
 * Holds the set of registered field rehydrators.
 *
 * Built via the `content_graph.field_rehydrator` service tag. The
 * EntityApplier asks the registry "do you have a rehydrator for this
 * field type?" before applying each field. First match wins; ordering
 * is determined by service-tag priority (Drupal's standard collector).
 */
final class FieldRehydratorRegistry {

  /**
   * The registered field rehydrators.
   *
   * @var list<FieldRehydratorInterface>
   */
  private array $rehydrators = [];

  /**
   * Adds a rehydrator.
   *
   * Called by the compiler pass that processes tagged services in
   * service order.
   */
  public function addRehydrator(FieldRehydratorInterface $rehydrator): void {
    $this->rehydrators[] = $rehydrator;
  }

  /**
   * Returns the first rehydrator that claims a field type, or NULL.
   */
  public function rehydratorFor(string $fieldType): ?FieldRehydratorInterface {
    foreach ($this->rehydrators as $rehydrator) {
      if ($rehydrator->supportsFieldType($fieldType)) {
        return $rehydrator;
      }
    }
    return NULL;
  }

}
