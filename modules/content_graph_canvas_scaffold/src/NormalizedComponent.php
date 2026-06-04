<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_scaffold;

/**
 * One Cohesion component, normalized for scaffolding purposes.
 *
 * Produced by `CohesionComponentSchemaReader::read()`. Carries
 * the source identifiers (used by the generated mapping config),
 * a flat list of `NormalizedField` props, and a list of
 * `NormalizedSlot` dropzone targets.
 *
 * `cohesionComponentId` is the source key for
 * `CanvasMigrationMapping::source_type_id`. `targetMachineName`
 * is the sanitized version used as the Canvas SDC / Code Component
 * id (e.g. `cpt_image` → `cpt_image`, untouched in most cases).
 */
final readonly class NormalizedComponent {

  /**
   * @param list<NormalizedField> $fields
   * @param list<NormalizedSlot> $slots
   * @param list<string> $componentLevelNotes
   *   Operator-facing notes that apply to the component as a whole
   *   rather than a single prop / slot. Aggregated alongside the
   *   per-prop review notes into REVIEW_NOTES.md.
   * @param CanvasDependencies|null $canvasDependencies
   *   Inventory of external references found in this component's
   *   canvas tree (Drupal blocks, composite Cohesion refs, View
   *   elements, custom render elements). Aggregated across every
   *   scaffolded component into DEPENDENCIES.md.
   */
  public function __construct(
    public string $cohesionComponentId,
    public string $cohesionUuid,
    public string $label,
    public string $targetMachineName,
    public array $fields,
    public array $slots,
    public array $componentLevelNotes = [],
    public ?CanvasDependencies $canvasDependencies = NULL,
  ) {
  }

}
