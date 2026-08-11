<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\content_graph_staging\PackageBatch;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Serves the package a batch just built, once.
 *
 * The path comes from the operator's own tempstore rather than from the
 * request, so this route cannot be aimed at an arbitrary file on disk.
 * It is also scoped to the user who built it: packages routinely
 * contain unpublished and trashed content, and the permission alone
 * does not make one operator's export another's to read.
 */
final class PackageDownloadController extends ControllerBase {

  public function __construct(
    private readonly PrivateTempStoreFactory $tempStoreFactory,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('tempstore.private'));
  }

  /**
   * Streams the pending package, then forgets it.
   */
  public function download(): BinaryFileResponse {
    $store = $this->tempStoreFactory->get(PackageBatch::RESULT_KEY);
    $pending = $store->get('package');

    $path = is_array($pending) ? ($pending['path'] ?? NULL) : NULL;
    if (!is_string($path) || !is_file($path)) {
      throw new NotFoundHttpException('No package is waiting to be downloaded.');
    }

    $response = new BinaryFileResponse($path);
    $response->setContentDisposition(
      ResponseHeaderBag::DISPOSITION_ATTACHMENT,
      is_array($pending) ? (string) ($pending['filename'] ?? 'content-graph.zip') : 'content-graph.zip',
    );
    $response->headers->set('Content-Type', 'application/zip');
    // The bytes exist only to be handed over once. Leaving them behind
    // would accumulate whole-graph exports in private:// with nothing
    // ever cleaning them up.
    $response->deleteFileAfterSend(TRUE);
    $store->delete('package');

    return $response;
  }

}
