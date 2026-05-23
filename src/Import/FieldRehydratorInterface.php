<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

/**
 * Converts a packaged field payload back to a native Drupal field value.
 *
 * Companion to the export-side ContentGraphProvider plugins: where the
 * provider decides what to put INTO a package, a rehydrator decides
 * how to apply it BACK. Keyed by field type rather than entity type
 * because exotic field types (layout_section, entity_reference_revisions,
 * block_field) can appear on any entity, and the rehydration logic is
 * always field-type specific.
 *
 * Register implementations as services tagged `content_graph.field_rehydrator`;
 * the EntityApplier picks them up automatically.
 */
interface FieldRehydratorInterface {

  /**
   * Whether this rehydrator handles the given field type.
   */
  public function supportsFieldType(string $fieldType): bool;

  /**
   * Returns a Drupal field value ready for $entity->set($fieldName, $value).
   *
   * @param string $fieldName
   *   Field name being applied. Provided for log messages and for
   *   rehydrators that vary behavior by field name.
   * @param array $packagedValues
   *   The `values` list from the packaged field payload as emitted by
   *   the matching ContentGraphProvider's serializeForPackage().
   *
   * @return array{
   *   values: array,
   *   warnings: list<string>,
   *   }
   *   `values` is what to pass to $entity->set(); `warnings` is a list of
   *   non-fatal notes the orchestrator should surface to the operator.
   */
  public function rehydrate(string $fieldName, array $packagedValues): array;

}
