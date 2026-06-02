<?php

declare(strict_types=1);

namespace Drupal\content_graph_cohesion_to_canvas;

use Drupal\content_graph_cohesion_to_canvas\Mapping\CohesionToCanvasMappingInterface;
use Drupal\Core\Config\Entity\ConfigEntityListBuilder;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Lists Cohesion → Canvas mapping configs.
 */
final class CohesionToCanvasMappingListBuilder extends ConfigEntityListBuilder {

  /**
   * {@inheritdoc}
   */
  public function buildHeader(): array {
    return [
      'label' => new TranslatableMarkup('Label'),
      'cohesion_component_id' => new TranslatableMarkup('Cohesion source'),
      'canvas_component_id' => new TranslatableMarkup('Canvas target'),
      'field_count' => new TranslatableMarkup('Mapped fields'),
      'strategy' => new TranslatableMarkup('component_content strategy'),
    ] + parent::buildHeader();
  }

  /**
   * {@inheritdoc}
   */
  public function buildRow(EntityInterface $entity): array {
    if (!$entity instanceof CohesionToCanvasMappingInterface) {
      return parent::buildRow($entity);
    }
    return [
      'label' => $entity->label(),
      'cohesion_component_id' => $entity->getCohesionComponentId(),
      'canvas_component_id' => $entity->getCanvasComponentId(),
      'field_count' => (string) count($entity->getFieldMapping()),
      'strategy' => $entity->getComponentContentTargetStrategy(),
    ] + parent::buildRow($entity);
  }

}
