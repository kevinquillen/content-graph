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
   *   rather than a single prop / slot — e.g. "this component was
   *   empty so a default `content` slot was injected to give it
   *   something to render in the editor." Aggregated alongside the
   *   per-prop review notes into REVIEW_NOTES.md.
   */
  public function __construct(
    public string $cohesionComponentId,
    public string $cohesionUuid,
    public string $label,
    public string $targetMachineName,
    public array $fields,
    public array $slots,
    public array $componentLevelNotes = [],
  ) {
  }

}
