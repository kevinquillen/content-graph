<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Convert;

/**
 * One Canvas `component_tree` field item value object.
 *
 * The TreeConverter walks a source tree and emits these in
 * document order; the bulk runner (Phase 5) packs them into a
 * canvas_page entity's component_tree field. Mirrors the shape
 * Canvas's `ComponentTreeItem` field type stores at runtime:
 *
 * - `uuid` — the component INSTANCE uuid, carried from source
 *   1:1 (Cohesion's canvas[*].uuid). Stays stable across the
 *   migration so any references to the instance survive.
 * - `parentUuid` — uuid of the parent instance, or NULL for a
 *   root-level item. Encodes the tree's shape via items, not
 *   nesting.
 * - `slot` — Canvas slot name when nested, or NULL for root.
 *   Resolved from the parent component's slot_mapping (Cohesion
 *   dropzone UUID → Canvas slot name).
 * - `componentId` — the Canvas Component config id (target),
 *   resolved via the mapping registry.
 * - `componentVersion` — the active version hash on the target
 *   Canvas Component config. May be NULL when the resolver can't
 *   find the component (with a warning recorded at conversion
 *   time).
 * - `inputs` — the InstanceConverter's output, keyed by Canvas
 *   prop name.
 * - `label` — optional editor-visible label for the instance.
 *   Canvas component_tree items can carry one; we pass it
 *   through when present in source data, leave NULL otherwise.
 */
final readonly class ComponentTreeItem {

  /**
   * @param array<string, mixed> $inputs
   */
  public function __construct(
    public string $uuid,
    public ?string $parentUuid,
    public ?string $slot,
    public string $componentId,
    public ?string $componentVersion,
    public array $inputs,
    public ?string $label = NULL,
  ) {
  }

  /**
   * Returns TRUE when this is a root-level item (no parent).
   */
  public function isRoot(): bool {
    return $this->parentUuid === NULL;
  }

  /**
   * Serializes to the array shape Canvas's component_tree field
   * expects when written via Drupal's entity field API.
   *
   * @return array<string, mixed>
   */
  public function toFieldItem(): array {
    return [
      'uuid' => $this->uuid,
      'parent_uuid' => $this->parentUuid,
      'slot' => $this->slot,
      'component_id' => $this->componentId,
      'component_version' => $this->componentVersion,
      'inputs' => $this->inputs,
      'label' => $this->label,
    ];
  }

}
