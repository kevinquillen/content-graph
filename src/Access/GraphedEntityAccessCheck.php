<?php

declare(strict_types=1);

namespace Drupal\content_graph\Access;

use Drupal\content_graph\GraphIndexerInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Routing\Access\AccessInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Symfony\Component\Routing\Route;

/**
 * Denies the per-entity graph tabs when that entity is not graphed.
 *
 * The Content graph and Content JSON tabs are registered for every content
 * entity type with a canonical link, which predates there being any way to
 * scope the graph. Without this they appear on entities the site has
 * excluded, and lead to a page describing a projection row that does not
 * exist.
 *
 * A route requirement cannot express this on its own, because exclusions
 * are per bundle as well as per entity type, so the decision needs the
 * actual entity. The check delegates to GraphIndexerInterface::supports(),
 * the same gate the save hooks, queue worker, live indexer and rebuild all
 * use, so a tab cannot disagree with what is actually indexed.
 *
 * Drupal hides a local task whose route denies access, so gating the route
 * removes the tab without the deriver needing to know anything about
 * configuration.
 */
final class GraphedEntityAccessCheck implements AccessInterface {

  public function __construct(
    private readonly GraphIndexerInterface $indexer,
  ) {
  }

  /**
   * Checks that the routed entity participates in the graph.
   *
   * @param \Symfony\Component\Routing\Route $route
   *   The route being accessed, carrying the entity type in its defaults.
   * @param \Drupal\Core\Routing\RouteMatchInterface $routeMatch
   *   The current route match, used to resolve the entity itself.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   Allowed when the entity is graphed, forbidden when configuration
   *   excludes its type or bundle.
   */
  public function access(Route $route, RouteMatchInterface $routeMatch): AccessResultInterface {
    $entityTypeId = (string) $route->getDefault('entity_type_id');
    if ($entityTypeId === '') {
      return AccessResult::neutral();
    }

    $entity = $routeMatch->getParameter($entityTypeId);
    if (!is_object($entity) || !method_exists($entity, 'getEntityTypeId')) {
      // Nothing resolved, so leave the decision to the route's other
      // requirements rather than inventing an answer.
      return AccessResult::neutral();
    }

    // Varies with the settings and with the entity, since a sibling bundle
    // may be graphed while this one is not.
    $result = AccessResult::allowedIf($this->indexer->supports($entity))
      ->addCacheableDependency($entity)
      ->addCacheTags(['config:content_graph.settings']);

    return $result->isAllowed()
      ? $result
      : $result->setReason('This entity type or bundle is excluded from the content graph.');
  }

}
