<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Entity;

use Drupal\content_graph_canvas_migration\Mapping\CanvasMigrationMappingInterface;
use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * @see \Drupal\content_graph_canvas_migration\Mapping\CanvasMigrationMappingInterface
 */
#[ConfigEntityType(
  id: 'canvas_migration_mapping',
  label: new TranslatableMarkup('Cohesion → Canvas mapping'),
  label_collection: new TranslatableMarkup('Cohesion → Canvas mappings'),
  label_singular: new TranslatableMarkup('Cohesion → Canvas mapping'),
  label_plural: new TranslatableMarkup('Cohesion → Canvas mappings'),
  config_prefix: 'mapping',
  admin_permission: 'administer canvas migration mappings',
  entity_keys: [
    'id' => 'id',
    'label' => 'label',
    'uuid' => 'uuid',
  ],
  config_export: [
    'id',
    'label',
    'source_builder',
    'source_type_id',
    'canvas_component_id',
    'field_mapping',
    'slot_mapping',
    'prop_defaults',
    'component_content_target_strategy',
  ],
  handlers: [
    'list_builder' => 'Drupal\content_graph_canvas_migration\CanvasMigrationMappingListBuilder',
    'form' => [
      'default' => 'Drupal\content_graph_canvas_migration\Form\CanvasMigrationMappingForm',
      'add' => 'Drupal\content_graph_canvas_migration\Form\CanvasMigrationMappingForm',
      'edit' => 'Drupal\content_graph_canvas_migration\Form\CanvasMigrationMappingForm',
      'delete' => 'Drupal\Core\Entity\EntityDeleteForm',
    ],
    'route_provider' => [
      'html' => 'Drupal\Core\Entity\Routing\AdminHtmlRouteProvider',
    ],
  ],
  links: [
    'collection' => '/admin/config/content-graph/migration-mappings',
    'add-form' => '/admin/config/content-graph/migration-mappings/add',
    'edit-form' => '/admin/config/content-graph/migration-mappings/{canvas_migration_mapping}',
    'delete-form' => '/admin/config/content-graph/migration-mappings/{canvas_migration_mapping}/delete',
  ],
)]
final class CanvasMigrationMapping extends ConfigEntityBase implements CanvasMigrationMappingInterface {

  protected string $id;

  protected string $label;

  /**
   * Source page-builder this mapping translates from.
   *
   * Discriminator for the eventual multi-builder design. v1 ships
   * Cohesion only; LB, Paragraphs, and Bricks are deferred until
   * each source builder's walker is implemented (see ADR / follow-
   * ups §2.5).
   */
  protected string $source_builder = 'cohesion';

  protected string $source_type_id = '';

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

  protected string $component_content_target_strategy = CanvasMigrationMappingInterface::STRATEGY_INLINE;

  /**
   * {@inheritdoc}
   */
  public function getSourceBuilder(): string {
    return $this->source_builder ?: 'cohesion';
  }

  /**
   * {@inheritdoc}
   */
  public function getSourceTypeId(): string {
    return $this->source_type_id;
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
      CanvasMigrationMappingInterface::STRATEGY_INLINE,
      CanvasMigrationMappingInterface::STRATEGY_PATTERN,
      CanvasMigrationMappingInterface::STRATEGY_CANVAS_PAGE,
    ], TRUE) ? $value : CanvasMigrationMappingInterface::STRATEGY_INLINE;
  }

}
