<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Scaffold;

/**
 * Reads Cohesion component definitions into a normalized shape.
 *
 * Implementations walk the `json_values` JSON (componentForm tree
 * for fields, canvas tree for dropzones, model dict for per-field
 * settings) and emit a `NormalizedComponent` with the
 * scaffolding-relevant data pre-extracted.
 */
interface CohesionComponentSchemaReaderInterface {

  /**
   * Parses one cohesion_component config entity's json_values.
   *
   * @param string $cohesionComponentId
   *   The cohesion_component config entity id (e.g. `cpt_image`).
   * @param string $label
   *   The cohesion_component label.
   * @param string $cohesionUuid
   *   The cohesion_component config entity uuid.
   * @param string $jsonValues
   *   The raw `json_values` string from the config.
   * @param string $stripPrefix
   *   Optional Cohesion-side prefix to strip from the generated
   *   targetMachineName so the destination Canvas component name
   *   doesn't carry Cohesion-isms. Default `cpt_`. Pass an empty
   *   string to disable stripping. Stripping is skipped (the full
   *   id is preserved) when the result would be empty or start
   *   with a non-letter character — preserves valid identifiers.
   *
   * @return NormalizedComponent
   */
  public function read(string $cohesionComponentId, string $label, string $cohesionUuid, string $jsonValues, string $stripPrefix = 'cpt_'): NormalizedComponent;

}
