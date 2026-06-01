<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging;

use Drupal\Core\Config\Entity\ConfigEntityListBuilder;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Builds the table listing staging destinations.
 */
final class StagingDestinationListBuilder extends ConfigEntityListBuilder {

  /**
   * {@inheritdoc}
   */
  public function buildHeader(): array {
    return [
      'label' => new TranslatableMarkup('Label'),
      'id' => new TranslatableMarkup('Machine name'),
      'base_url' => new TranslatableMarkup('Base URL'),
      'key_id' => new TranslatableMarkup('Auth key'),
    ] + parent::buildHeader();
  }

  /**
   * {@inheritdoc}
   */
  public function buildRow(EntityInterface $entity): array {
    if (!$entity instanceof StagingDestinationInterface) {
      return parent::buildRow($entity);
    }
    return [
      'label' => $entity->label(),
      'id' => $entity->id(),
      'base_url' => $entity->getBaseUrl(),
      'key_id' => $entity->getKeyId(),
    ] + parent::buildRow($entity);
  }

}
