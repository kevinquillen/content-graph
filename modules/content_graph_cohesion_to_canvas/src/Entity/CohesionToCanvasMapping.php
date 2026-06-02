<?php

declare(strict_types=1);

namespace Drupal\content_graph_cohesion_to_canvas\Entity;

use Drupal\content_graph_cohesion_to_canvas\Mapping\CohesionToCanvasMappingInterface;
use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * @see \Drupal\content_graph_cohesion_to_canvas\Mapping\CohesionToCanvasMappingInterface
 */
#[ConfigEntityType(
  id: 'cohesion_canvas_mapping',
  label: new TranslatableMarkup('Cohesion → Canvas mapping'),
  label_collection: new TranslatableMarkup('Cohesion → Canvas mappings'),
  label_singular: new TranslatableMarkup('Cohesion → Canvas mapping'),
  label_plural: new TranslatableMarkup('Cohesion → Canvas mappings'),
  config_prefix: 'mapping',
  admin_permission: 'administer cohesion to canvas mappings',
  entity_keys: [
    'id' => 'id',
    'label' => 'label',
    'uuid' => 'uuid',
  ],
  config_export: [
    'id',
    'label',
    'cohesion_component_id',
    'canvas_component_id',
    'field_mapping',
    'slot_mapping',
    'prop_defaults',
    'component_content_target_strategy',
  ],
  handlers: [
    'list_builder' => 'Drupal\content_graph_cohesion_to_canvas\CohesionToCanvasMappingListBuilder',
    'form' => [
      'default' => 'Drupal\content_graph_cohesion_to_canvas\Form\CohesionToCanvasMappingForm',
      'add' => 'Drupal\content_graph_cohesion_to_canvas\Form\CohesionToCanvasMappingForm',
      'edit' => 'Drupal\content_graph_cohesion_to_canvas\Form\CohesionToCanvasMappingForm',
      'delete' => 'Drupal\Core\Entity\EntityDeleteForm',
    ],
    'route_provider' => [
      'html' => 'Drupal\Core\Entity\Routing\AdminHtmlRouteProvider',
    ],
  ],
  links: [
    'collection' => '/admin/config/content-graph/migration-mappings',
    'add-form' => '/admin/config/content-graph/migration-mappings/add',
    'edit-form' => '/admin/config/content-graph/migration-mappings/{cohesion_canvas_mapping}',
    'delete-form' => '/admin/config/content-graph/migration-mappings/{cohesion_canvas_mapping}/delete',
  ],
)]
final class CohesionToCanvasMapping extends ConfigEntityBase implements CohesionToCanvasMappingInterface {

  protected string $id;

  protected string $label;

  protected string $cohesion_component_id = '';

  protected string $canvas_component_id = '';

  /**
   * @var array<string, string>
   */
  protected array $field_mapping = [];

  /**
   * @var array<string, string>
   */
  protected array $slot_mapping = [];

  /**
   * @var array<string, mixed>
   */
  protected array $prop_defaults = [];

  protected string $component_content_target_strategy = CohesionToCanvasMappingInterface::STRATEGY_INLINE;

  /**
   * {@inheritdoc}
   */
  public function getCohesionComponentId(): string {
    return $this->cohesion_component_id;
  }

  /**
   * {@inheritdoc}
   */
  public function getCanvasComponentId(): string {
    return $this->canvas_component_id;
  }

  /**
   * {@inheritdoc}
   */
  public function getFieldMapping(): array {
    return $this->field_mapping;
  }

  /**
   * {@inheritdoc}
   */
  public function getSlotMapping(): array {
    return $this->slot_mapping;
  }

  /**
   * {@inheritdoc}
   */
  public function getPropDefaults(): array {
    return $this->prop_defaults;
  }

  /**
   * {@inheritdoc}
   */
  public function getComponentContentTargetStrategy(): string {
    $value = $this->component_content_target_strategy;
    return in_array($value, [
      CohesionToCanvasMappingInterface::STRATEGY_INLINE,
      CohesionToCanvasMappingInterface::STRATEGY_PATTERN,
      CohesionToCanvasMappingInterface::STRATEGY_CANVAS_PAGE,
    ], TRUE) ? $value : CohesionToCanvasMappingInterface::STRATEGY_INLINE;
  }

}
