<?php

declare(strict_types=1);

namespace Drupal\content_graph_cohesion_to_canvas\Mapping;

use Drupal\Core\Config\Entity\ConfigEntityInterface;

/**
 * One Cohesion-component → Canvas-component mapping record.
 *
 * Each mapping pairs a Cohesion component (`cohesion_component_id`)
 * with a Canvas Component config (`canvas_component_id`) and
 * provides the per-field translation table the converter needs.
 *
 * The mapping is the operator's contract for what data flows where:
 *
 * - `field_mapping` — Cohesion's internal field UUIDs (the keys
 *   inside `model[<instance_uuid>]` in cohesion_layout's json_values)
 *   → Canvas SDC prop names.
 * - `slot_mapping` — Cohesion dropzone UUIDs → Canvas slot names.
 *   Used when a component has nested children that need to land in
 *   a specific Canvas slot rather than the default.
 * - `prop_defaults` — values to write for Canvas props that the
 *   source data doesn't supply (operator's choice for required
 *   target props without source equivalents).
 * - `component_content_target_strategy` — when this mapping covers
 *   a `component_content` source, which Canvas target to produce
 *   (inline / pattern / canvas_page). Ignored for cohesion_layout
 *   sources.
 */
interface CohesionToCanvasMappingInterface extends ConfigEntityInterface {

  /**
   * Allowed values for component_content_target_strategy.
   *
   * See ADR 0003 §2.5 in docs/follow-ups.md for the rationale on
   * each strategy.
   */
  public const STRATEGY_INLINE = 'inline';
  public const STRATEGY_PATTERN = 'pattern';
  public const STRATEGY_CANVAS_PAGE = 'canvas_page';

  /**
   * Returns the Cohesion componentId this mapping applies to.
   */
  public function getCohesionComponentId(): string;

  /**
   * Returns the Canvas Component config entity id this mapping
   * translates to.
   */
  public function getCanvasComponentId(): string;

  /**
   * Returns the field-UUID → Canvas-prop-name map.
   *
   * @return array<string, string>
   */
  public function getFieldMapping(): array;

  /**
   * Returns the dropzone-UUID → Canvas-slot-name map.
   *
   * @return array<string, string>
   */
  public function getSlotMapping(): array;

  /**
   * Returns the Canvas-prop-name → default-value map.
   *
   * @return array<string, mixed>
   */
  public function getPropDefaults(): array;

  /**
   * Returns the component_content target strategy when the source
   * is a component_content entity rather than a cohesion_layout.
   *
   * @return self::STRATEGY_*
   */
  public function getComponentContentTargetStrategy(): string;

}
