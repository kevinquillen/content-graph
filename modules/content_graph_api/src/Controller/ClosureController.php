<?php

declare(strict_types=1);

namespace Drupal\content_graph_api\Controller;

use Drupal\content_graph\GraphTraversalInterface;
use Drupal\content_graph_api\Access\GraphAccessWrapper;
use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Returns the dependency closure of one or more roots, access-filtered.
 *
 * The closure says what exists and how it connects. With
 * `include_fields` it also carries each entity's field values, read from
 * the live entity and filtered by field access, so a consumer no longer
 * needs one JSON:API request per entity to render anything. Reference
 * fields stay out of the payload because they are already the edges.
 *
 * Values come from the loaded entity rather than the projection's stored
 * `document`. Correct field access needs the entity in memory anyway, so
 * serving the stored copy saves nothing, and that copy can be stale
 * relative to the access decision just made against the live one.
 *
 * Request body (JSON):
 *
 *   {
 *     "roots": [{"entity_type": "node", "uuid": "..."}, ...],
 *     "depth": 3,
 *     "include_fields": true
 *   }
 *
 * Response body:
 *
 *   {
 *     "roots":     [...],
 *     "entities":  [...],
 *     "edges":     [...],
 *     "redacted_count": <int>
 *   }
 *
 * Caching: the response carries the cacheability of every access decision
 * made while filtering, so it varies exactly as much as those decisions
 * did and is invalidated by a change to any entity in the closure. The
 * ETag folds in the values of those same contexts, because content hashes
 * alone would hand two callers with different field access the same tag
 * for different bodies.
 *
 * This endpoint is POST, since a roots list can be long, so Dynamic Page
 * Cache will not store it either way: its request policy refuses anything
 * that is not GET or HEAD. The metadata is still correct and still governs
 * the ETag.
 */
final class ClosureController extends ControllerBase {

  public function __construct(
    private readonly GraphTraversalInterface $traversal,
    private readonly GraphAccessWrapper $access,
    private readonly AccountInterface $apiUser,
    private readonly CacheContextsManager $cacheContextsManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('content_graph.traversal'),
      $container->get('content_graph_api.access_wrapper'),
      $container->get('current_user'),
      $container->get('cache_contexts_manager'),
    );
  }

  /**
   * Handles POST /api/content-graph/closure.
   */
  public function closure(Request $request): Response {
    $body = json_decode((string) $request->getContent(), TRUE);
    if (!is_array($body)) {
      throw new BadRequestHttpException('Request body must be a JSON object.');
    }
    $roots = $this->parseRoots($body['roots'] ?? []);
    if ($roots === []) {
      throw new BadRequestHttpException('At least one root is required.');
    }
    $depth = isset($body['depth']) && is_int($body['depth']) ? (int) $body['depth'] : 50;
    $includeFields = ($body['include_fields'] ?? FALSE) === TRUE;

    $cacheability = new CacheableMetadata();
    $closure = $this->traversal->dependencyClosure($roots, $depth);
    $filtered = $this->access->filterClosure($closure, $this->apiUser, $cacheability, $includeFields);

    $payload = [
      'roots' => $roots,
      'entities' => $filtered['entities'],
      'edges' => $filtered['edges'],
      'missing' => $filtered['missing'],
      'redacted_count' => $filtered['redacted_count'],
    ];

    $etag = $this->computeEtag($filtered['entities'], $cacheability);
    if ($request->headers->get('If-None-Match') === $etag) {
      // Deliberately not a cacheable response: a 304 carries no body to
      // vary, and letting Dynamic Page Cache store one would have it
      // replayed to a caller whose ETag does not match.
      return new Response('', 304, ['ETag' => $etag]);
    }
    $response = new CacheableJsonResponse($payload);
    $response->addCacheableDependency($cacheability);
    $response->headers->set('ETag', $etag);
    return $response;
  }

  /**
   * Parses and validates the raw roots payload into typed root selectors.
   *
   * @param mixed $rawRoots
   *   The decoded `roots` value from the request body.
   *
   * @return list<array{entity_type: string, uuid: string}>
   *   The valid root selectors, skipping any malformed entries.
   */
  private function parseRoots(mixed $rawRoots): array {
    if (!is_array($rawRoots)) {
      return [];
    }
    $roots = [];
    foreach ($rawRoots as $root) {
      if (!is_array($root)) {
        continue;
      }
      $entityType = (string) ($root['entity_type'] ?? '');
      $uuid = (string) ($root['uuid'] ?? '');
      if ($entityType !== '' && $uuid !== '') {
        $roots[] = ['entity_type' => $entityType, 'uuid' => $uuid];
      }
    }
    return $roots;
  }

  /**
   * Computes an ETag from the visible content and who is asking.
   *
   * Content hashes alone are not enough. Two callers with different field
   * access see the same set of entities and would therefore have been
   * handed the same ETag for different bodies, so any shared cache keyed
   * on it could serve one caller's fields to another.
   *
   * The concrete values of whatever cache contexts the access decisions
   * actually varied on are folded in, which is the same basis Drupal's
   * own variation cache uses. A response that varies only on
   * `user.permissions` therefore still shares an ETag across everyone
   * holding the same permissions, rather than degrading to per-user.
   *
   * @param list<array> $entities
   *   The visible entity rows, each carrying a content_hash.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   The metadata collected while filtering, whose contexts identify the
   *   caller for the purposes of this response.
   */
  private function computeEtag(array $entities, CacheableMetadata $cacheability): string {
    $hashes = [];
    foreach ($entities as $row) {
      $hashes[] = (string) ($row['content_hash'] ?? '');
    }
    sort($hashes);

    $contextKeys = $this->cacheContextsManager
      ->convertTokensToKeys($cacheability->getCacheContexts())
      ->getKeys();
    sort($contextKeys);

    return '"' . hash('sha256', implode("\n", array_merge($hashes, ['|'], $contextKeys))) . '"';
  }

}
