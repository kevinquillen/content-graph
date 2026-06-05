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
 *
 * Codex finding #4 hardened the write side:
 *
 *   - Route now requires the dedicated `write layout position cache`
 *     permission and a `_csrf_token` query parameter.
 *   - This controller enforces hard caps on body size, node count,
 *     and node id length, plus rejects non-finite coordinates
 *     (Infinity / NaN). Previously the body was unbounded — a
 *     legitimate or malicious caller could store arbitrarily large
 *     payloads in the graph database.
 */
final class LayoutPositionCacheController extends ControllerBase {

  /**
   * Hard cap on the PUT request body size in bytes.
   *
   * Even a maximally-populated cytoscape graph (10K nodes × ~60
   * bytes per {x,y} entry) lands well under 1 MB. 2 MB gives ~3×
   * headroom while keeping the limit small enough that a flood of
   * legitimate writes can't fill the table.
   */
  private const MAX_BODY_BYTES = 2 * 1024 * 1024;

  /**
   * Hard cap on the number of node positions per write.
   *
   * Cytoscape comfortably renders ~10K nodes; positions for more
   * are unlikely to be a legitimate single-graph payload.
   */
  private const MAX_NODES = 10_000;

  /**
   * Hard cap on the length of a single node id (in characters).
   *
   * Drupal entity ids are typically `<entity_type>:<int>` or
   * `<entity_type>:<uuid>`; both fit in well under 100 chars.
   * 256 absorbs any reasonable derived shapes the JS produces
   * while bounding the column width per row.
   */
  private const MAX_NODE_ID_LENGTH = 256;

  public function __construct(
    private readonly LayoutPositionCache $cache,
  ) {
  }

  /**
   *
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
    $raw = (string) $request->getContent();
    if (strlen($raw) > self::MAX_BODY_BYTES) {
      return new JsonResponse([
        'error' => 'payload_too_large',
        'message' => sprintf('Request body exceeds %d bytes.', self::MAX_BODY_BYTES),
      ], 413);
    }
    $decoded = json_decode($raw, TRUE);
    if (!is_array($decoded)) {
      return new JsonResponse(['error' => 'invalid_body', 'message' => 'Body must be a JSON object.'], 400);
    }
    if (count($decoded) > self::MAX_NODES) {
      return new JsonResponse([
        'error' => 'too_many_nodes',
        'message' => sprintf('Body contains %d nodes; max is %d.', count($decoded), self::MAX_NODES),
      ], 400);
    }
    $clean = [];
    foreach ($decoded as $id => $pos) {
      if (!is_string($id) || $id === '' || strlen($id) > self::MAX_NODE_ID_LENGTH) {
        continue;
      }
      if (!is_array($pos) || !isset($pos['x'], $pos['y'])) {
        continue;
      }
      if (!is_numeric($pos['x']) || !is_numeric($pos['y'])) {
        continue;
      }
      $x = (float) $pos['x'];
      $y = (float) $pos['y'];
      // is_finite() rejects INF, -INF, and NaN. Without this guard
      // an attacker (or a JS bug) could store sentinel values that
      // break downstream layout math or JSON serialization.
      if (!is_finite($x) || !is_finite($y)) {
        continue;
      }
      $clean[$id] = ['x' => $x, 'y' => $y];
    }
    if ($clean === []) {
      return new JsonResponse(['error' => 'no_valid_positions', 'message' => 'No valid positions in body.'], 400);
    }
    $this->cache->set($hash, $clean);
    return new Response('', 204);
  }

}
