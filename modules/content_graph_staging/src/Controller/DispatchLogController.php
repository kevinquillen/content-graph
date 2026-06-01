<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Controller;

use Drupal\content_graph_staging\Dispatch\DispatchLogInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Renders the dispatch log listing at
 * /admin/content/content-graph/dispatches.
 */
final class DispatchLogController extends ControllerBase {

  public function __construct(
    private readonly DispatchLogInterface $dispatchLog,
    private readonly DateFormatterInterface $dateFormatter,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(DispatchLogInterface::class),
      $container->get('date.formatter'),
    );
  }

  /**
   * Lists recent dispatches.
   */
  public function listDispatches(): array {
    $rows = $this->dispatchLog->recent(100);

    $tableRows = [];
    foreach ($rows as $row) {
      $tableRows[] = [
        $this->dateFormatter->format((int) ($row['dispatched_at'] ?? 0), 'short'),
        $row['destination_id'] ?? '',
        $row['package_uuid'] ?? '',
        $row['remote_job_uuid'] ?: '—',
        $row['status'] ?? '',
        (int) ($row['root_count'] ?? 0),
        $this->formatBytes((int) ($row['bytes_uploaded'] ?? 0)),
        $row['error'] ? mb_strimwidth((string) $row['error'], 0, 80, '…') : '',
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
      ],
      '#rows' => $tableRows,
      '#empty' => new TranslatableMarkup('No dispatches recorded yet.'),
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
