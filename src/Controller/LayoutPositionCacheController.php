<?php

declare(strict_types=1);

namespace Drupal\content_graph\Controller;

use Drupal\content_graph\LayoutPositionCache;
use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Exposes cytoscape layout cache lookups and writes over HTTP.
 *
 * GET returns the persisted positions for a closure hash, 404 on miss.
 * PUT stores positions emitted after a fresh layout pass. Subsequent
 * loads of the same closure paint instantly with a `preset` layout
 * instead of replaying breadthfirst.
 */
final class LayoutPositionCacheController extends ControllerBase {

  public function __construct(
    private readonly LayoutPositionCache $cache,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get('content_graph.layout_position_cache'));
  }

  /**
   * Reads positions for a closure hash, or 404 if absent.
   */
  public function read(string $hash): Response {
    if (!LayoutPositionCache::isValidHash($hash)) {
      throw new NotFoundHttpException();
    }
    $positions = $this->cache->get($hash);
    if ($positions === NULL) {
      return new JsonResponse(['cached' => FALSE], 404);
    }
    return new JsonResponse(['cached' => TRUE, 'positions' => $positions]);
  }

  /**
   * Stores positions for a closure hash.
   *
   * Body must be a JSON object mapping node id (string) to {x, y}
   * numeric coordinates. Malformed shapes return 400; valid shapes
   * write and return 204.
   */
  public function write(Request $request, string $hash): Response {
    if (!LayoutPositionCache::isValidHash($hash)) {
      throw new NotFoundHttpException();
    }
    $decoded = json_decode((string) $request->getContent(), TRUE);
    if (!is_array($decoded)) {
      return new JsonResponse(['error' => 'Body must be a JSON object.'], 400);
    }
    $clean = [];
    foreach ($decoded as $id => $pos) {
      if (!is_string($id) || !is_array($pos)) {
        continue;
      }
      if (!isset($pos['x'], $pos['y']) || !is_numeric($pos['x']) || !is_numeric($pos['y'])) {
        continue;
      }
      $clean[$id] = ['x' => (float) $pos['x'], 'y' => (float) $pos['y']];
    }
    if ($clean === []) {
      return new JsonResponse(['error' => 'No valid positions in body.'], 400);
    }
    $this->cache->set($hash, $clean);
    return new Response('', 204);
  }

}
