<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration;

use Drupal\content_graph_canvas_migration\Mapping\CanvasMigrationMappingInterface;
use Drupal\Core\Config\Entity\ConfigEntityListBuilder;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Lists Canvas migration mapping configs.
 */
final class CanvasMigrationMappingListBuilder extends ConfigEntityListBuilder {

  /**
   * {@inheritdoc}
   */
  public function buildHeader(): array {
    return [
      'label' => new TranslatableMarkup('Label'),
      'source_builder' => new TranslatableMarkup('Source builder'),
      'source_type_id' => new TranslatableMarkup('Source type'),
      'canvas_component_id' => new TranslatableMarkup('Canvas target'),
      'field_count' => new TranslatableMarkup('Mapped fields'),
      'strategy' => new TranslatableMarkup('Reuse strategy'),
    ] + parent::buildHeader();
  }

  /**
   * {@inheritdoc}
   */
  public function buildRow(EntityInterface $entity): array {
    if (!$entity instanceof CanvasMigrationMappingInterface) {
      return parent::buildRow($entity);
    }
    return [
      'label' => $entity->label(),
      'source_builder' => $entity->getSourceBuilder(),
      'source_type_id' => $entity->getSourceTypeId(),
      'canvas_component_id' => $entity->getCanvasComponentId(),
      'field_count' => (string) count($entity->getFieldMapping()),
      'strategy' => $entity->getComponentContentTargetStrategy(),
    ] + parent::buildRow($entity);
  }

}
