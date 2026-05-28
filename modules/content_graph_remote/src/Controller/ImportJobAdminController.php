<?php

declare(strict_types=1);

namespace Drupal\content_graph_remote\Controller;

use Drupal\content_graph\Import\Async\ImportJob;
use Drupal\content_graph\Import\Async\ImportJobStatus;
use Drupal\content_graph\Import\Async\ImportJobStoreInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Render\Element\Pager;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Admin listing page for async import jobs.
 *
 * Surfaces the same data three other places do (status endpoint,
 * Drush, log lines) — central truth is the
 * content_graph_import_job table; everything here is a read.
 *
 * Not a Views integration in v1; a Views handler set is in the
 * "if we get demand for filter UX" pile. Plain controller +
 * render-array table covers the operator use case: scan recent
 * jobs, click into a specific one for details.
 */
final class ImportJobAdminController implements ContainerInjectionInterface {

  use StringTranslationTrait;

  /**
   * Max jobs to render on the list page.
   *
   * Operators with high churn paginate by status filter or by
   * operator filter (route query params). Default page is the
   * most-recent N regardless of state so the operator sees
   * what's happening right now.
   */
  private const PAGE_SIZE = 50;

  public function __construct(
    private readonly ImportJobStoreInterface $jobStore,
    private readonly TimeInterface $time,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('content_graph.import.async.job_store'),
      $container->get('datetime.time'),
    );
  }

  /**
   * List page: recent jobs across all operators.
   *
   * Optional query filters:
   * - ?operator=UUID — restrict to one operator
   * - ?status=queued|processing|completed|failed — restrict to one state
   */
  public function listJobs(Request $request): array {
    $operatorFilter = $request->query->get('operator');
    $statusFilter = $request->query->get('status');

    $jobs = $operatorFilter !== NULL && $operatorFilter !== ''
      ? $this->jobStore->listForOperator((string) $operatorFilter, self::PAGE_SIZE)
      : $this->jobStore->listAll(self::PAGE_SIZE);
    if ($statusFilter !== NULL && $statusFilter !== '') {
      $jobs = array_values(array_filter(
        $jobs,
        static fn (ImportJob $j): bool => $j->status->value === $statusFilter,
      ));
    }

    $rows = array_map(fn (ImportJob $j): array => $this->formatRow($j), $jobs);

    return [
      '#type' => 'container',
      'header' => [
        '#markup' => '<p>' . $this->t('Recent async import jobs. Filter via ?status=queued|processing|completed|failed or ?operator={uuid} in the URL.') . '</p>',
      ],
      'table' => [
        '#type' => 'table',
        '#header' => [
          $this->t('Job UUID'),
          $this->t('Status'),
          $this->t('Operator'),
          $this->t('Size'),
          $this->t('Received'),
          $this->t('Duration'),
          $this->t('Outcome'),
        ],
        '#rows' => $rows,
        '#empty' => $this->t('No async import jobs on this site.'),
      ],
      '#attached' => [
        'library' => ['system/admin'],
      ],
      '#cache' => [
        // Job rows mutate every cron tick; admin page should not be
        // cached.
        'max-age' => 0,
      ],
    ];
  }

  /**
   * Formats one job row for the admin table.
   */
  private function formatRow(ImportJob $job): array {
    $sizeKB = number_format($job->packageSize / 1024, 1) . ' KB';
    $age = $this->humanDuration($this->time->getCurrentTime() - $job->receivedAt) . ' ago';
    $duration = '—';
    if ($job->startedAt !== NULL) {
      $end = $job->completedAt ?? $this->time->getCurrentTime();
      $duration = $this->humanDuration($end - $job->startedAt);
    }
    $outcome = $job->status->value;
    if ($job->failureKind !== NULL) {
      $outcome .= ' / ' . $job->failureKind;
    }
    if ($job->status === ImportJobStatus::Processing) {
      $outcome .= sprintf(' (%d/%d)', $job->progressCurrent, $job->progressTotal);
    }
    return [
      'data' => [
        ['data' => $job->jobUuid, 'class' => ['cg-job-uuid']],
        $job->status->value,
        $job->operatorUuid ?? '—',
        $sizeKB,
        $age,
        $duration,
        $outcome,
      ],
    ];
  }

  /**
   * Formats seconds as a short human string ("3m 15s", "2h 4m", "5d").
   */
  private function humanDuration(int $seconds): string {
    if ($seconds < 60) {
      return $seconds . 's';
    }
    if ($seconds < 3600) {
      return sprintf('%dm %ds', intdiv($seconds, 60), $seconds % 60);
    }
    if ($seconds < 86400) {
      return sprintf('%dh %dm', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
    }
    return sprintf('%dd', intdiv($seconds, 86400));
  }

}
