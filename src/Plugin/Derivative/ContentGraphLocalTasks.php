<?php

declare(strict_types=1);

namespace Drupal\content_graph\Plugin\Derivative;

use Drupal\Component\Plugin\Derivative\DeriverBase;
use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\Discovery\ContainerDeriverInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Derives a "Content graph" local task per content entity type.
 *
 * Mirrors ContentGraphRouteSubscriber so the tab automatically appears on
 * the canonical task list of any content entity type that exposes a
 * canonical link template.
 */
final class ContentGraphLocalTasks extends DeriverBase implements ContainerDeriverInterface {

  use StringTranslationTrait;

  /**
   * Constructs the deriver.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, $base_plugin_id): self {
    return new self($container->get('entity_type.manager'));
  }

  /**
   * {@inheritdoc}
   */
  public function getDerivativeDefinitions($base_plugin_definition): array {
    foreach ($this->entityTypeManager->getDefinitions() as $entity_type_id => $entity_type) {
      if (!$entity_type instanceof ContentEntityTypeInterface) {
        continue;
      }
      if (!$entity_type->hasLinkTemplate('canonical')) {
        continue;
      }
      $this->derivatives[$entity_type_id . '.graph'] = $base_plugin_definition + [
        'title' => $this->t('Content graph'),
        'route_name' => "entity.{$entity_type_id}.content_graph",
        'base_route' => "entity.{$entity_type_id}.canonical",
        'weight' => 30,
      ];
      $this->derivatives[$entity_type_id . '.json'] = $base_plugin_definition + [
        'title' => $this->t('Content JSON'),
        'route_name' => "entity.{$entity_type_id}.content_json",
        'base_route' => "entity.{$entity_type_id}.canonical",
        'weight' => 31,
      ];
    }
    return $this->derivatives;
  }

}
