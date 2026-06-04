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
   *
   * @return NormalizedComponent
   */
  public function read(string $cohesionComponentId, string $label, string $cohesionUuid, string $jsonValues): NormalizedComponent;

}
