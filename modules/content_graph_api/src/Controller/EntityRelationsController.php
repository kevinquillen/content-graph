<?php

declare(strict_types=1);

namespace Drupal\content_graph_api\Controller;

use Drupal\content_graph\GraphDatabaseInterface;
use Drupal\content_graph_api\Access\GraphAccessWrapper;
use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Returns the immediate inbound + outbound edges of one entity.
 *
 * Faster than the closure endpoint for "related content" queries that
 * only need direct neighbors. Access enforcement is identical: the
 * caller's view permission filters both entity rows and their edges,
 * and a `redacted_count` reports how many neighbors were dropped
 * without naming them.
 *
 * Unlike the closure endpoint this one is GET, so it is the only route
 * here Dynamic Page Cache will actually store. That makes attaching
 * correct cacheability load-bearing rather than merely tidy: a cacheable
 * response carrying no contexts would be stored once and replayed to
 * every subsequent caller regardless of what they are allowed to see. The
 * metadata comes from the access decisions themselves, so the variation
 * matches the filtering exactly.
 *
 * Field values are deliberately not offered here. This endpoint answers
 * "what is next to this", and a caller wanting values has the closure
 * endpoint's include_fields for that.
 */
final class EntityRelationsController extends ControllerBase {

  public function __construct(
    private readonly GraphDatabaseInterface $graphDatabase,
    private readonly GraphAccessWrapper $access,
    private readonly AccountInterface $apiUser,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('content_graph.database'),
      $container->get('content_graph_api.access_wrapper'),
      $container->get('current_user'),
    );
  }

  /**
   * Handles GET /api/content-graph/entity/{entity_type}/{uuid}/relations.
   */
  public function relations(string $entity_type, string $uuid): Response {
    $rows = $this->graphDatabase->rows(
      'content_graph_entity',
      ['entity_type' => $entity_type, 'uuid' => $uuid],
    );
    $entityRow = reset($rows);
    if ($entityRow === FALSE) {
      throw new NotFoundHttpException();
    }
    // Apply access on the root first; refuse to disclose neighbor
    // structure for entities the caller cannot see themselves.
    $cacheability = new CacheableMetadata();
    $rootClosure = $this->access->filterClosure(
      ['entities' => [$entityRow], 'edges' => [], 'missing' => [], 'cycles' => []],
      $this->apiUser,
      $cacheability,
    );
    if ($rootClosure['entities'] === []) {
      throw new NotFoundHttpException();
    }

    $outgoing = $this->graphDatabase->rows(
      'content_graph_edge',
      ['source_entity_type' => $entity_type, 'source_uuid' => $uuid],
    );
    $incoming = $this->graphDatabase->rows(
      'content_graph_edge',
      ['target_entity_type' => $entity_type, 'target_uuid' => $uuid],
    );

    // Filter neighbors via the closure wrapper so identical disclosure
    // boundary rules apply to all paths.
    $neighborEntities = $this->collectNeighborEntities($outgoing, $incoming, $entity_type, $uuid);
    $filtered = $this->access->filterClosure(
      ['entities' => $neighborEntities, 'edges' => array_merge($outgoing, $incoming), 'missing' => [], 'cycles' => []],
      $this->apiUser,
      $cacheability,
    );

    $response = new CacheableJsonResponse([
      'entity' => $rootClosure['entities'][0],
      'outgoing' => array_values(array_filter(
        $filtered['edges'],
        static fn ($edge) => ($edge['source_entity_type'] ?? '') === $entity_type && ($edge['source_uuid'] ?? '') === $uuid,
      )),
      'incoming' => array_values(array_filter(
        $filtered['edges'],
        static fn ($edge) => ($edge['target_entity_type'] ?? '') === $entity_type && ($edge['target_uuid'] ?? '') === $uuid,
      )),
      'redacted_count' => $filtered['redacted_count'],
    ]);
    $response->addCacheableDependency($cacheability);
    return $response;
  }

  /**
   * Loads the rows of every distinct neighbor referenced by the edges.
   *
   * @param list<array> $outgoing
   *   Outgoing edges from the anchor entity.
   * @param list<array> $incoming
   *   Incoming edges to the anchor entity.
   * @param string $excludeType
   *   Entity type of the anchor, excluded from the neighbor set.
   * @param string $excludeUuid
   *   UUID of the anchor, excluded from the neighbor set.
   *
   * @return list<array>
   *   The de-duplicated neighbor entity rows.
   */
  private function collectNeighborEntities(array $outgoing, array $incoming, string $excludeType, string $excludeUuid): array {
    $keys = [];
    foreach ($outgoing as $edge) {
      $type = (string) ($edge['target_entity_type'] ?? '');
      $uuid = (string) ($edge['target_uuid'] ?? '');
      if ($type === '' || $uuid === '') {
        continue;
      }
      if ($type === $excludeType && $uuid === $excludeUuid) {
        continue;
      }
      $keys[$type . ':' . $uuid] = [$type, $uuid];
    }
    foreach ($incoming as $edge) {
      $type = (string) ($edge['source_entity_type'] ?? '');
      $uuid = (string) ($edge['source_uuid'] ?? '');
      if ($type === '' || $uuid === '') {
        continue;
      }
      if ($type === $excludeType && $uuid === $excludeUuid) {
        continue;
      }
      $keys[$type . ':' . $uuid] = [$type, $uuid];
    }
    $rows = [];
    foreach ($keys as [$type, $uuid]) {
      $found = $this->graphDatabase->rows(
        'content_graph_entity',
        ['entity_type' => $type, 'uuid' => $uuid],
      );
      foreach ($found as $row) {
        $rows[] = $row;
      }
    }
    return $rows;
  }

}
