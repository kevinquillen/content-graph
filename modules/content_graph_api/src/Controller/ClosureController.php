<?php

declare(strict_types=1);

namespace Drupal\content_graph_api\Controller;

use Drupal\content_graph\GraphTraversalInterface;
use Drupal\content_graph\Access\GraphAccessWrapper;
use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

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
 *     "fields": ["title", "field_summary"]
 *   }
 *
 * `fields` names exactly what to return, so a caller asking for two
 * fields is not sent forty. Omit it for structure only, or pass
 * `"include_fields": true` for every readable field, which is the
 * over-fetching case and exists mainly for exploration.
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
 *
 * Cost is bounded because the caller controls it. Roots, depth and result
 * size are all capped, and exceeding any of them is an error rather than a
 * silent truncation: a partial closure would carry edges pointing at
 * entities missing from the payload, which reads as a broken graph rather
 * than a refused request. Without these an authenticated caller could ask
 * for an arbitrarily deep traversal over every root at once and exhaust
 * the worker, which is a denial of service available to anyone holding the
 * API permission.
 */
final class ClosureController extends ControllerBase {

  /**
   * Fallbacks used when content_graph_api.settings is absent.
   *
   * Config is the source of truth, since a limit hardcoded to reject
   * legitimate content leaves an operator patching code. These exist only
   * so the endpoint stays bounded if the module is enabled before its
   * config lands.
   *
   * There was previously a separate, higher limit for structure-only
   * responses. Measured closure sizes did not justify it: the worst among
   * the 25 most-connected nodes on a real site was 52 entities, so the
   * two tiers were distinguishing costs that never diverge in practice.
   */
  private const DEFAULTS = [
    'max_roots' => 100,
    'max_depth' => 20,
    'max_entities' => 100,
    'max_edges_per_direction' => 100,
  ];

  public function __construct(
    private readonly GraphTraversalInterface $traversal,
    private readonly GraphAccessWrapper $access,
    private readonly AccountInterface $apiUser,
    private readonly CacheContextsManager $cacheContextsManager,
  ) {
  }

  /**
   * Reads one configured limit, falling back to its shipped default.
   *
   * @param string $name
   *   The setting key.
   *
   * @return int
   *   The limit, never below 1.
   */
  private function limit(string $name): int {
    // ControllerBase::config() rather than an injected factory: the base
    // class already declares a $configFactory property, and redeclaring it
    // as a promoted readonly constructor argument is a fatal error.
    $value = $this->config('content_graph_api.settings')->get($name);
    $value = is_int($value) ? $value : self::DEFAULTS[$name];
    return max(1, $value);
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
    $maxRoots = $this->limit('max_roots');
    if (count($roots) > $maxRoots) {
      throw new BadRequestHttpException(sprintf(
        'Too many roots: %d requested, %d is the maximum. Split the request.',
        count($roots),
        $maxRoots,
      ));
    }
    // A present-but-wrong depth is rejected rather than ignored. Treating
    // "3" as absent silently gave the caller the maximum depth when they
    // had asked for the shallowest, which is the opposite of their intent
    // and invisible in the response.
    if (array_key_exists('depth', $body) && !is_int($body['depth'])) {
      throw new BadRequestHttpException('"depth" must be an integer.');
    }
    $maxDepth = $this->limit('max_depth');
    $depth = $body['depth'] ?? $maxDepth;
    if ($depth < 0 || $depth > $maxDepth) {
      throw new BadRequestHttpException(sprintf(
        'Depth must be between 0 and %d.',
        $maxDepth,
      ));
    }
    $fieldNames = $this->parseFieldNames($body['fields'] ?? NULL);
    // Naming fields is itself the request for them, so include_fields only
    // has to be given when the caller wants everything.
    $includeFields = $fieldNames !== NULL || ($body['include_fields'] ?? FALSE) === TRUE;

    $cacheability = new CacheableMetadata();
    $closure = $this->traversal->dependencyClosure($roots, $depth);

    // Checked before filtering, since filtering is what loads and
    // serializes entities and is therefore the part worth not doing. The
    // cap is enforced rather than applied silently: truncating a closure
    // would hand back a graph with edges pointing at entities absent from
    // the payload, which is worse than a refusal.
    $limit = $this->limit('max_entities');
    $found = count($closure['entities'] ?? []);
    if ($found > $limit) {
      throw new UnprocessableEntityHttpException(sprintf(
        'The closure contains %d entities, above the limit of %d. Reduce depth or use fewer roots.',
        $found,
        $limit,
      ));
    }

    $filtered = $this->access->filterClosure($closure, $this->apiUser, $cacheability, $includeFields, $fieldNames, $roots);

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
   * Parses the requested field list.
   *
   * Returning only what was asked for is the point: a caller that needs a
   * title and one field should not be sent every field on every entity in
   * the closure. Narrowing here also skips an access check per unwanted
   * field, so it is cheaper as well as smaller.
   *
   * @param mixed $raw
   *   The decoded `fields` value, expected to be a list of strings.
   *
   * @return list<string>|null
   *   The requested names, or NULL when none were requested.
   */
  private function parseFieldNames(mixed $raw): ?array {
    if (!is_array($raw)) {
      return NULL;
    }
    $names = [];
    foreach ($raw as $name) {
      if (is_string($name) && $name !== '') {
        $names[$name] = $name;
      }
    }
    if ($names === []) {
      throw new BadRequestHttpException('"fields" must be a non-empty list of field names, or omitted.');
    }
    return array_values($names);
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
