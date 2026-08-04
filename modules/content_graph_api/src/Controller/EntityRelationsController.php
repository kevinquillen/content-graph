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

  /**
   * Fallback used when content_graph_api.settings is absent.
   *
   * Without a bound this endpoint's cost is set by how popular the anchor
   * is, not by the caller's request, and popularity is unbounded. Measured
   * on a real site, one file carried 4,641 incoming edges and one user
   * 4,337; a single GET would have loaded and serialized every neighbour.
   *
   * Capped rather than refused, unlike the closure endpoint. There a
   * partial result would be a broken graph, whereas a neighbour list is
   * inherently a list, so returning the first page and saying so is
   * useful where refusing a popular term would not be.
   */
  private const DEFAULT_MAX_EDGES_PER_DIRECTION = 100;

  public function __construct(
    private readonly GraphDatabaseInterface $graphDatabase,
    private readonly GraphAccessWrapper $access,
    private readonly AccountInterface $apiUser,
  ) {
  }

  /**
   * Reads the configured per-direction edge cap.
   */
  private function maxEdgesPerDirection(): int {
    // ControllerBase::config(), not an injected factory: the base class
    // already declares $configFactory and redeclaring it as a promoted
    // readonly property is a fatal error.
    $value = $this->config('content_graph_api.settings')->get('max_edges_per_direction');
    return max(1, is_int($value) ? $value : self::DEFAULT_MAX_EDGES_PER_DIRECTION);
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

    [$outgoing, $outgoingTruncated] = $this->boundedEdges(
      ['source_entity_type' => $entity_type, 'source_uuid' => $uuid],
    );
    [$incoming, $incomingTruncated] = $this->boundedEdges(
      ['target_entity_type' => $entity_type, 'target_uuid' => $uuid],
    );

    // Filter neighbors via the closure wrapper so identical disclosure
    // boundary rules apply to all paths.
    //
    // The anchor is passed in alongside them, using the row already
    // cleared by $rootClosure above. It has to be: filterClosure() keeps
    // an edge only when both of its endpoints are visible, and every edge
    // here has the anchor at one end, so omitting it silently discarded
    // every edge and the endpoint returned empty lists for both
    // directions. collectNeighborEntities() excludes the anchor because
    // it is not its own neighbour, which is right for that method and
    // wrong as input to the filter.
    $neighborEntities = $this->collectNeighborEntities($outgoing, $incoming, $entity_type, $uuid);
    $filtered = $this->access->filterClosure(
      [
        'entities' => array_merge([$rootClosure['entities'][0]], $neighborEntities),
        'edges' => array_merge($outgoing, $incoming),
        'missing' => [],
        'cycles' => [],
      ],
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
      // Reported rather than applied silently: a consumer that cannot tell
      // a complete neighbour list from a first page will treat the cap as
      // the truth.
      'truncated' => $outgoingTruncated || $incomingTruncated,
      'edge_limit' => $this->maxEdgesPerDirection(),
    ]);
    $response->addCacheableDependency($cacheability);
    return $response;
  }

  /**
   * Reads at most MAX_EDGES_PER_DIRECTION edges matching the conditions.
   *
   * Streams with iterate() rather than rows(), so an anchor with tens of
   * thousands of edges never materializes them all just to discard most.
   * One extra row is read past the cap purely to learn whether more exist,
   * which is enough for a consumer to know to narrow without the cost of a
   * separate count.
   *
   * @param array<string, mixed> $conditions
   *   Column equality conditions identifying one direction.
   *
   * @return array{0: list<array>, 1: bool}
   *   The capped edge rows, and whether more were available.
   */
  private function boundedEdges(array $conditions): array {
    $max = $this->maxEdgesPerDirection();
    $rows = [];
    foreach ($this->graphDatabase->iterate('content_graph_edge', $conditions, ['id' => 'ASC']) as $row) {
      $rows[] = $row;
      if (count($rows) > $max) {
        return [array_slice($rows, 0, $max), TRUE];
      }
    }
    return [$rows, FALSE];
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
