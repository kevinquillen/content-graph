<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Mapping;

use Drupal\Core\Config\Entity\ConfigEntityInterface;

/**
 * One source-component → Canvas-component mapping record.
 *
 * Each mapping pairs a source page-builder's component type
 * (identified by `source_builder` + `source_type_id`) with a
 * Canvas Component config (`canvas_component_id`) and provides
 * the per-field translation table the converter needs.
 *
 * v1 only supports `source_builder=cohesion`; the multi-builder
 * design is in place for Layout Builder, Paragraphs, and Bricks
 * to land later without schema changes. See follow-ups §2.5 for
 * the generalization plan.
 *
 * The mapping is the operator's contract for what data flows where:
 *
 * - `field_mapping` — source field identifiers (Cohesion field UUIDs,
 *   paragraph field machine names, etc.) → Canvas SDC prop names.
 * - `slot_mapping` — source-builder slot/dropzone identifiers →
 *   Canvas slot names. Used when a component has nested children
 *   that need to land in a specific Canvas slot rather than the
 *   default.
 * - `prop_defaults` — values to write for Canvas props that the
 *   source data doesn't supply (operator's choice for required
 *   target props without source equivalents).
 * - `component_content_target_strategy` — for sources that have
 *   a reusable-content-instance concept (Cohesion's component_content,
 *   LB's inline blocks), which Canvas target to produce
 *   (inline / pattern / canvas_page). Ignored for sources without
 *   the concept (Paragraphs).
 */
interface CanvasMigrationMappingInterface extends ConfigEntityInterface {

  /**
   * Allowed values for source_builder.
   *
   * v1 ships only Cohesion. The other constants reserve the
   * vocabulary so config-sync and tests can reference them
   * before each builder's walker lands.
   */
  public const SOURCE_COHESION = 'cohesion';
  public const SOURCE_LAYOUT_BUILDER = 'layout_builder';
  public const SOURCE_PARAGRAPHS = 'paragraphs';
  public const SOURCE_BRICKS = 'bricks';

  /**
   * Allowed values for component_content_target_strategy.
   *
   * See follow-ups §2.5 for the rationale on each strategy.
   */
  public const STRATEGY_INLINE = 'inline';
  public const STRATEGY_PATTERN = 'pattern';
  public const STRATEGY_CANVAS_PAGE = 'canvas_page';

  /**
   * Returns the source builder this mapping applies to.
   *
   * @return self::SOURCE_*
   */
  public function getSourceBuilder(): string;

  /**
   * Returns the source-builder-specific type identifier this
   * mapping applies to.
   *
   * - Cohesion: componentId machine name (e.g. `cpt_ect_hero`)
   * - Layout Builder: layout plugin id or block_content bundle
   * - Paragraphs: paragraph bundle machine name
   * - Bricks: brick id (when that walker lands)
   */
  public function getSourceTypeId(): string;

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
