<?php

declare(strict_types=1);

namespace Drupal\content_graph_cohesion_to_canvas\Convert;

use Drupal\content_graph_cohesion_to_canvas\Mapping\CohesionToCanvasMappingInterface;

/**
 * Converts one Cohesion component instance into a Canvas inputs JSON.
 *
 * Input: the contents of `model[<instance_uuid>]` from a
 * cohesion_layout's json_values (a map keyed by Cohesion field UUID).
 * Plus the mapping that says how those field UUIDs translate to
 * Canvas prop names.
 *
 * Output: an InstanceConversionResult carrying the produced inputs
 * map (keyed by Canvas prop name) plus an audit trail (dropped
 * fields, defaults applied, translator warnings).
 *
 * Stateless and pure aside from the injected ReferenceValueTranslator.
 * No Drupal bootstrap required; the converter is unit-testable
 * against fixture data without entity loads, database access, or
 * Canvas being installed.
 *
 * The tree-walking (which produces the parent_uuid + slot structure)
 * is Phase 3's responsibility — this service converts ONE instance
 * at a time. The tree converter calls into this per node it visits.
 */
final readonly class InstanceConverter {

  public function __construct(
    private ReferenceValueTranslator $translator,
  ) {
  }

  /**
   * Converts one model entry into Canvas inputs.
   *
   * @param array<string, mixed> $model
   *   Field-UUID-keyed map from `model[<instance_uuid>]`.
   * @param CohesionToCanvasMappingInterface $mapping
   *   The component's mapping record.
   */
  public function convert(array $model, CohesionToCanvasMappingInterface $mapping): InstanceConversionResult {
    $fieldMapping = $mapping->getFieldMapping();
    $propDefaults = $mapping->getPropDefaults();
    $inputs = [];
    $dropped = [];
    $warnings = [];

    foreach ($model as $fieldUuid => $value) {
      if (!isset($fieldMapping[$fieldUuid])) {
        // Source field has no mapping target — record + skip. The
        // caller's --unmapped policy decides what to do with this list.
        $dropped[$fieldUuid] = 'no_mapping';
        continue;
      }
      $propName = $fieldMapping[$fieldUuid];
      $result = $this->translator->translate($value);
      $inputs[$propName] = $result->value;
      foreach ($result->warnings as $w) {
        $warnings[] = $propName . ': ' . $w;
      }
    }

    // Apply defaults for any Canvas props not set by source data.
    // Iteration order matters: do this AFTER the source loop so
    // explicit source values win over defaults.
    $defaultsApplied = [];
    foreach ($propDefaults as $propName => $defaultValue) {
      if (!array_key_exists($propName, $inputs)) {
        $inputs[$propName] = $defaultValue;
        $defaultsApplied[] = $propName;
      }
    }

    return new InstanceConversionResult(
      inputs: $inputs,
      droppedFields: $dropped,
      defaultsApplied: $defaultsApplied,
      warnings: $warnings,
    );
  }

}
