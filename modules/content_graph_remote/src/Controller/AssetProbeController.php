<?php

declare(strict_types=1);

namespace Drupal\content_graph_remote\Controller;

use Drupal\content_graph\Import\AssetApplierInterface;
use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Answers which packaged asset bytes this site already holds.
 *
 * Asset bytes dominate package size. A typical homepage push measured 12.7
 * MB, of which 12.6 MB was twelve image files and only 1.1 MB was entity
 * JSON. The receiving site almost always already has those images, so
 * shipping them again is the single largest waste in the transfer.
 *
 * Endpoint contract:
 *
 *   POST /content-graph/assets/probe
 *   Authorization: Basic <base64 user:pass>   (or session cookie)
 *   Content-Type:  application/json
 *   body: {"assets": [{"uri": "public://a.jpg", "sha256": "<hex>"}, ...]}
 *
 *   200 OK {"known": ["<hex>", ...]}   the subset already present here
 *   400    malformed body
 *
 * The sender omits the returned hashes from the zip. No package format
 * change is needed: assets.json still lists every row, only the bytes are
 * left out, and AssetApplier already short-circuits on its own
 * content-addressed check before it ever reads a package entry.
 *
 * Answering reveals whether specific bytes exist on this site, so the route
 * requires the same credentials and permission as the import endpoints.
 */
final class AssetProbeController extends ControllerBase {

  /**
   * Upper bound on rows accepted in one probe.
   *
   * Each row costs a realpath plus a file hash, so an unbounded list would
   * be an easy way to make the target hash its entire filesystem.
   */
  private const MAX_ROWS = 2000;

  public function __construct(
    protected AssetApplierInterface $assetApplier,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(AssetApplierInterface::class),
    );
  }

  /**
   * Returns the subset of submitted asset hashes this site already holds.
   */
  public function probe(Request $request): JsonResponse {
    try {
      $payload = json_decode((string) $request->getContent(), TRUE, 32, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $e) {
      return new JsonResponse([
        'error' => 'malformed_body',
        'message' => 'Request body must be JSON: ' . $e->getMessage(),
      ], 400);
    }

    $rows = $payload['assets'] ?? NULL;
    if (!is_array($rows)) {
      return new JsonResponse([
        'error' => 'malformed_body',
        'message' => 'Expected an "assets" array of {uri, sha256} rows.',
      ], 400);
    }
    if (count($rows) > self::MAX_ROWS) {
      return new JsonResponse([
        'error' => 'too_many_rows',
        'message' => sprintf('At most %d asset rows may be probed per request.', self::MAX_ROWS),
      ], 400);
    }

    $known = [];
    foreach ($rows as $row) {
      if (!is_array($row)) {
        continue;
      }
      $uri = isset($row['uri']) ? (string) $row['uri'] : '';
      $sha256 = isset($row['sha256']) ? (string) $row['sha256'] : '';
      // Reject anything that is not a plain hex digest before touching the
      // filesystem, so a crafted value cannot steer the lookup.
      if ($uri === '' || preg_match('/^[a-f0-9]{64}$/', $sha256) !== 1) {
        continue;
      }
      if ($this->assetApplier->holdsBytes($uri, $sha256)) {
        $known[$sha256] = TRUE;
      }
    }

    return new JsonResponse(['known' => array_keys($known)]);
  }

}
