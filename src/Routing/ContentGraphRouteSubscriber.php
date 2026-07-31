<?php

declare(strict_types=1);

namespace Drupal\content_graph\Routing;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Routing\RouteSubscriberBase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Registers a Content graph preview route for every content entity type.
 *
 * Mounts the graph preview at {canonical}/content-graph for any content
 * entity type that exposes a canonical link template, so the route no longer
 * has to be declared per type in YAML.
 */
final class ContentGraphRouteSubscriber extends RouteSubscriberBase {

  /**
   * Constructs the route subscriber.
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
  protected function alterRoutes(RouteCollection $collection): void {
    foreach ($this->entityTypeManager->getDefinitions() as $entity_type_id => $entity_type) {
      if (!$entity_type instanceof ContentEntityTypeInterface) {
        continue;
      }
      if (!$entity_type->hasLinkTemplate('canonical')) {
        continue;
      }
      $canonical = $entity_type->getLinkTemplate('canonical');
      $graphRoute = new Route(
        $canonical . '/content-graph',
        [
          '_controller' => '\Drupal\content_graph\Controller\ContentGraphEntityPreviewController::entity',
          '_title' => 'Content graph',
          'entity_type_id' => $entity_type_id,
        ],
        [
          '_entity_access' => $entity_type_id . '.view',
          '_permission' => 'view content graph',
          // Hides the tab for entity types and bundles the site has
          // excluded from the graph, so it cannot describe a projection
          // row that does not exist.
          '_content_graph_graphed' => 'TRUE',
        ],
        [
          'parameters' => [
            $entity_type_id => ['type' => 'entity:' . $entity_type_id],
          ],
          // Treat the per-entity preview as an admin route so the
          // configured admin theme (Gin, Claro, etc.) renders the page
          // and the graph styles inherit admin chrome.
          '_admin_route' => TRUE,
        ]
      );
      $collection->add("entity.{$entity_type_id}.content_graph", $graphRoute);

      $jsonRoute = new Route(
        $canonical . '/content-json',
        [
          '_controller' => '\Drupal\content_graph\Controller\ContentGraphEntityPreviewController::entityContentJson',
          '_title' => 'Content JSON',
          'entity_type_id' => $entity_type_id,
        ],
        [
          '_entity_access' => $entity_type_id . '.view',
          '_permission' => 'view content graph',
          // Hides the tab for entity types and bundles the site has
          // excluded from the graph, so it cannot describe a projection
          // row that does not exist.
          '_content_graph_graphed' => 'TRUE',
        ],
        [
          'parameters' => [
            $entity_type_id => ['type' => 'entity:' . $entity_type_id],
          ],
          '_admin_route' => TRUE,
        ]
      );
      $collection->add("entity.{$entity_type_id}.content_json", $jsonRoute);
    }
  }

}
