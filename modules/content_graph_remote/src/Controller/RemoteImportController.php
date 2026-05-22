<?php

declare(strict_types=1);

namespace Drupal\content_graph_remote\Controller;

use Drupal\content_graph\Import\ImportApplierInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Receives a promotion package over HTTP and applies it.
 *
 * Endpoint contract:
 *
 *   POST /content-graph/import
 *   Authorization: Basic <base64 user:pass>   (or session cookie)
 *   Content-Type:  multipart/form-data
 *   form field:    package = <zip bytes>
 *   form field:    rollback_on_failure = "1" | "0" (optional, default "1")
 *
 *   200 OK + ImportApplyReport JSON when started.
 *   400 when the upload is malformed.
 *   413 when the upload exceeds php max_upload_filesize (handled by web
 *       server, not by this controller).
 *
 * Auth is enforced by the route's _permission + _auth; this controller
 * does not look at headers itself. PHP / web-server upload limits cap
 * package size — operators with multi-GB packages must raise both
 * upload_max_filesize and post_max_size on the receiver.
 */
final class RemoteImportController extends ControllerBase {

  public function __construct(
    private readonly ImportApplierInterface $applier,
    private readonly AccountInterface $remoteOperator,
    private readonly EntityTypeManagerInterface $userResolver,
    private readonly FileSystemInterface $remoteFileSystem,
    private readonly LoggerChannelFactoryInterface $remoteLoggerFactory,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('content_graph.import.applier'),
      $container->get('current_user'),
      $container->get('entity_type.manager'),
      $container->get('file_system'),
      $container->get('logger.factory'),
    );
  }

  /**
   * Accepts the uploaded package and runs the importer.
   */
  public function receive(Request $request): JsonResponse {
    $uploadedFile = $request->files->get('package');
    if ($uploadedFile === NULL) {
      throw new BadRequestHttpException('Missing "package" form field in upload.');
    }
    if (!$uploadedFile->isValid()) {
      throw new BadRequestHttpException(sprintf('Upload error: %s', $uploadedFile->getErrorMessage()));
    }

    $tempPath = $this->remoteFileSystem->tempnam('temporary://', 'cg-remote-');
    if ($tempPath === FALSE) {
      $this->remoteLoggerFactory->get('content_graph_remote')->error('Failed to allocate temp file for incoming package.');
      return new JsonResponse(['error' => 'Server temp allocation failed.'], 500);
    }
    $tempReal = $this->remoteFileSystem->realpath($tempPath) ?: $tempPath;

    try {
      $uploadedFile->move(dirname($tempReal), basename($tempReal));

      $rollback = TRUE;
      if ($request->request->has('rollback_on_failure')) {
        $rollback = (bool) $request->request->get('rollback_on_failure');
      }

      $operatorUuid = $this->currentUserUuid();
      $this->remoteLoggerFactory->get('content_graph_remote')->info(
        'Remote import received from operator @uuid, rollback=@rb',
        ['@uuid' => $operatorUuid ?? '(none)', '@rb' => $rollback ? 'on' : 'off'],
      );

      $report = $this->applier->apply(
        packagePath: $tempReal,
        operatorUuid: $operatorUuid,
        progress: NULL,
        rollbackOnFailure: $rollback,
      );

      $status = $report->completed ? 200 : ($report->started ? 409 : 400);
      return new JsonResponse($report->toArray(), $status);
    }
    finally {
      if (file_exists($tempReal)) {
        @unlink($tempReal);
      }
    }
  }

  /**
   * Resolves the authenticated account's UUID for audit attribution.
   */
  private function currentUserUuid(): ?string {
    $account = $this->userResolver->getStorage('user')->load($this->remoteOperator->id());
    return $account instanceof EntityInterface ? (string) $account->uuid() : NULL;
  }

}
