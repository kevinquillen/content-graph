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
      'flags' => new TranslatableMarkup('Flags'),
    ] + parent::buildHeader();
  }

  /**
   * {@inheritdoc}
   */
  public function buildRow(EntityInterface $entity): array {
    if (!$entity instanceof StagingDestinationInterface) {
      return parent::buildRow($entity);
    }
    $flags = [];
    if ($entity->isInsecureAllowed()) {
      $flags[] = [
        '#markup' => '<span style="background:#c00;color:#fff;padding:2px 6px;border-radius:3px;font-weight:bold;font-size:0.85em">INSECURE</span>',
      ];
    }
    if ($entity->isProtected()) {
      $flags[] = [
        '#markup' => '<span style="background:#005a8c;color:#fff;padding:2px 6px;border-radius:3px;font-weight:bold;font-size:0.85em">PROTECTED</span>',
      ];
    }
    return [
      'label' => $entity->label(),
      'id' => $entity->id(),
      'base_url' => $entity->getBaseUrl(),
      'key_id' => $entity->getKeyId(),
      'flags' => ['data' => $flags],
    ] + parent::buildRow($entity);
  }

}
