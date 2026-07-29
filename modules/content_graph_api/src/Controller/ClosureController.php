<?php

declare(strict_types=1);

namespace Drupal\content_graph_api\Controller;

use Drupal\content_graph\GraphTraversalInterface;
use Drupal\content_graph_api\Access\GraphAccessWrapper;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Returns the dependency closure of one or more roots, access-filtered.
 *
 * Pairs with JSON:API: the closure tells the consumer what exists and
 * how it connects; the consumer hydrates entities via JSON:API where
 * field-level access enforcement happens. The two layers compose; this
 * controller never returns field values.
 *
 * Request body (JSON):
 *
 *   {
 *     "roots": [{"entity_type": "node", "uuid": "..."}, ...],
 *     "depth": 3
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
 * Caching: ETag is the SHA-256 of the concatenated content_hashes of
 * every visible entity. Consumers send If-None-Match on revalidation;
 * matching hash returns 304 with no body. Per-role server response
 * caching is deferred to a later commit.
 */
final class ClosureController extends ControllerBase {

  public function __construct(
    private readonly GraphTraversalInterface $traversal,
    private readonly GraphAccessWrapper $access,
    private readonly AccountInterface $apiUser,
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

    $closure = $this->traversal->dependencyClosure($roots, $depth);
    $filtered = $this->access->filterClosure($closure, $this->apiUser);

    $payload = [
      'roots' => $roots,
      'entities' => $filtered['entities'],
      'edges' => $filtered['edges'],
      'missing' => $filtered['missing'],
      'redacted_count' => $filtered['redacted_count'],
    ];

    $etag = $this->computeEtag($filtered['entities']);
    if ($request->headers->get('If-None-Match') === $etag) {
      return new Response('', 304, ['ETag' => $etag]);
    }
    $response = new JsonResponse($payload);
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
   * Computes a stable ETag from every visible entity's content_hash.
   *
   * @param list<array> $entities
   *   The visible entity rows, each carrying a content_hash.
   */
  private function computeEtag(array $entities): string {
    $hashes = [];
    foreach ($entities as $row) {
      $hashes[] = (string) ($row['content_hash'] ?? '');
    }
    sort($hashes);
    return '"' . hash('sha256', implode("\n", $hashes)) . '"';
  }

}
