<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas\Schema;

/**
 * Resolves a Canvas Component's input-prop schema for reference walking.
 *
 * The provider's serialization + the rehydrator's apply both need to
 * know which input prop names are entity_reference shapes and to
 * which entity type. Both depend on this interface; the default
 * implementation reads from the live Component config entity.
 */
interface CanvasComponentSchemaReaderInterface {

  /**
   * Returns the entity-reference prop schemas for one Component.
   *
   * @return array<string, array{target_type: string, multi_value: bool}>
   *   Map keyed by input prop name. Empty array when the Component
   *   has no entity_reference props OR when the Component config
   *   isn't installed on this site.
   */
  public function entityReferenceProps(string $componentId): array;

  /**
   * Convenience: TRUE when at least one prop is a reference.
   */
  public function hasEntityReferenceProps(string $componentId): bool;

}
