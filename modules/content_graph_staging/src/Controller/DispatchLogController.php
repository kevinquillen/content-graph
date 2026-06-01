<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Controller;

use Drupal\content_graph\Import\Async\AsyncRemoteImportClientInterface;
use Drupal\content_graph_staging\Dispatch\DispatchLogInterface;
use Drupal\content_graph_staging\Entity\StagingDestination;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Link;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Renders the dispatch log listing at
 * /admin/content/content-graph/dispatches.
 */
final class DispatchLogController extends ControllerBase {

  public function __construct(
    private readonly DispatchLogInterface $dispatchLog,
    private readonly DateFormatterInterface $dateFormatter,
    private readonly AsyncRemoteImportClientInterface $remoteClient,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(DispatchLogInterface::class),
      $container->get('date.formatter'),
      $container->get(AsyncRemoteImportClientInterface::class),
    );
  }

  /**
   * Lists recent dispatches.
   */
  public function listDispatches(): array {
    $rows = $this->dispatchLog->recent(100);

    $tableRows = [];
    foreach ($rows as $row) {
      $jobUuid = (string) ($row['remote_job_uuid'] ?? '');
      $statusToken = (string) ($row['status_token'] ?? '');
      // Linkable when both the job UUID and token are present —
      // failed dispatches have neither.
      $jobCell = ($jobUuid !== '' && $statusToken !== '')
        ? Link::fromTextAndUrl(
          $jobUuid,
          Url::fromRoute('content_graph_staging.dispatch_status', ['dispatch_id' => (int) $row['id']]),
        )->toRenderable()
        : ($jobUuid ?: '—');
      $links = [];
      $rootsJson = (string) ($row['roots_json'] ?? '');
      if ($rootsJson !== '') {
        $links[] = Link::fromTextAndUrl(
          new TranslatableMarkup('Retry'),
          Url::fromRoute('content_graph_staging.dispatch_retry', ['dispatch_id' => (int) $row['id']]),
        )->toRenderable();
      }
      // Cancel only makes sense when the remote actually received the
      // job; failed dispatches and dispatches missing a token are
      // not cancellable.
      if ($jobUuid !== '' && $statusToken !== '' && ($row['status'] ?? '') === 'sent') {
        $links[] = ['#markup' => ' | '];
        $links[] = Link::fromTextAndUrl(
          new TranslatableMarkup('Cancel'),
          Url::fromRoute('content_graph_staging.dispatch_cancel', ['dispatch_id' => (int) $row['id']]),
        )->toRenderable();
      }
      $tableRows[] = [
        $this->dateFormatter->format((int) ($row['dispatched_at'] ?? 0), 'short'),
        $row['destination_id'] ?? '',
        $row['package_uuid'] ?? '',
        ['data' => $jobCell],
        $row['status'] ?? '',
        (int) ($row['root_count'] ?? 0),
        $this->formatBytes((int) ($row['bytes_uploaded'] ?? 0)),
        $row['error'] ? mb_strimwidth((string) $row['error'], 0, 80, '…') : '',
        ['data' => $links],
      ];
    }

    return [
      '#type' => 'table',
      '#header' => [
        new TranslatableMarkup('Dispatched'),
        new TranslatableMarkup('Destination'),
        new TranslatableMarkup('Package UUID'),
        new TranslatableMarkup('Remote job UUID'),
        new TranslatableMarkup('Status'),
        new TranslatableMarkup('Roots'),
        new TranslatableMarkup('Size'),
        new TranslatableMarkup('Error'),
        new TranslatableMarkup('Actions'),
      ],
      '#rows' => $tableRows,
      '#empty' => new TranslatableMarkup('No dispatches recorded yet.'),
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Proxies the remote's /content-graph/import-job/{uuid} status into
   * an admin-rendered page.
   *
   * Reads the stored token from the local dispatch row and uses it as
   * the X-Content-Graph-Status-Token. The remote responds with the
   * job's current state (queued/processing/succeeded/failed) which we
   * render verbatim as a pre-formatted JSON block for now — purposely
   * minimal so the operator sees exactly what the remote reported.
   */
  public function status(int $dispatch_id): array {
    $row = $this->dispatchLog->load($dispatch_id);
    if ($row === NULL) {
      throw new NotFoundHttpException();
    }
    $remoteJobUuid = (string) ($row['remote_job_uuid'] ?? '');
    $statusToken = (string) ($row['status_token'] ?? '');
    $destinationId = (string) ($row['destination_id'] ?? '');
    if ($remoteJobUuid === '' || $statusToken === '') {
      return [
        '#markup' => '<p>' . $this->t('This dispatch never reached the remote, so no status is available. Local error: <code>@err</code>', [
          '@err' => (string) ($row['error'] ?? 'unknown'),
        ]) . '</p>',
      ];
    }
    $destination = StagingDestination::load($destinationId);
    if ($destination === NULL) {
      return [
        '#markup' => '<p>' . $this->t('Destination "@id" no longer exists; cannot fetch status. The remote may still hold the job.', ['@id' => $destinationId]) . '</p>',
      ];
    }
    try {
      $payload = $this->remoteClient->getStatus(
        $destination->getBaseUrl(),
        $remoteJobUuid,
        $statusToken,
      );
    }
    catch (\Throwable $e) {
      return [
        '#markup' => '<p>' . $this->t('Status fetch failed: <code>@msg</code>', ['@msg' => $e->getMessage()]) . '</p>',
      ];
    }
    return [
      'summary' => [
        '#markup' => '<p>' . $this->t('Job <code>@uuid</code> on <strong>@dest</strong> — state: <strong>@state</strong>', [
          '@uuid' => $remoteJobUuid,
          '@dest' => $destinationId,
          '@state' => (string) ($payload['status'] ?? 'unknown'),
        ]) . '</p>',
      ],
      'payload' => [
        '#type' => 'details',
        '#title' => $this->t('Full payload'),
        '#open' => TRUE,
        'json' => [
          '#prefix' => '<pre>',
          '#suffix' => '</pre>',
          '#plain_text' => json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        ],
      ],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Human-readable size formatting for log rows.
   */
  private function formatBytes(int $bytes): string {
    if ($bytes <= 0) {
      return '—';
    }
    $units = ['B', 'KB', 'MB', 'GB'];
    $i = 0;
    $value = (float) $bytes;
    while ($value >= 1024 && $i < count($units) - 1) {
      $value /= 1024;
      $i++;
    }
    return sprintf('%.1f %s', $value, $units[$i]);
  }

}
