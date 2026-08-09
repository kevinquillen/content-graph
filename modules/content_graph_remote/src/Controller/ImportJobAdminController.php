<?php

declare(strict_types=1);

namespace Drupal\content_graph_remote\Controller;

use Drupal\content_graph\Import\Async\ImportJob;
use Drupal\content_graph\Import\Async\ImportJobStatus;
use Drupal\content_graph\Import\Async\ImportJobStoreInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Link;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The import log: what this site has imported, and what happened to it.
 *
 * The receiving end's counterpart to the dispatch log. A dispatch log
 * answers "what did we send"; this answers "what arrived and how did it
 * go", which is the question behind every report that a promotion did not
 * show up. Central truth is the content_graph_import_job table and
 * everything here is a read.
 *
 * Status is a route parameter rather than a query string so the filters
 * can be local tasks — tabs an operator can see and click, instead of a
 * URL convention they have to be told about. Not a Views integration:
 * the job table is not an entity type, so every row would need a load to
 * become a Views row for no gain over a render-array table.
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
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('content_graph.import.async.job_store'),
      $container->get('datetime.time'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * List page: recent jobs, optionally narrowed to one status.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   Carries the optional ?operator={uuid} filter.
   * @param string|null $status
   *   Route parameter from the status tabs. NULL on the unfiltered tab.
   */
  public function listJobs(Request $request, ?string $status = NULL): array {
    $operatorFilter = $request->query->get('operator');

    $jobs = $operatorFilter !== NULL && $operatorFilter !== ''
      ? $this->jobStore->listForOperator((string) $operatorFilter, self::PAGE_SIZE)
      : $this->jobStore->listAll($status === NULL ? self::PAGE_SIZE : self::PAGE_SIZE * 4);
    if ($status !== NULL) {
      // Filtered here rather than in SQL because the store's listing API
      // is status-agnostic. The wider fetch above keeps a filtered tab
      // from looking empty just because the newest 50 rows were all one
      // status; it is then trimmed back to a page.
      $jobs = array_values(array_filter(
        $jobs,
        static fn (ImportJob $j): bool => $j->status->value === $status,
      ));
      $jobs = array_slice($jobs, 0, self::PAGE_SIZE);
    }

    $rows = array_map(fn (ImportJob $j): array => $this->formatRow($j), $jobs);

    return [
      '#type' => 'container',
      'table' => [
        '#type' => 'table',
        '#header' => [
          $this->t('Job UUID'),
          $this->t('Status'),
          $this->t('Pushed by'),
          $this->t('Size'),
          $this->t('Received'),
          $this->t('Duration'),
          $this->t('Outcome'),
        ],
        '#rows' => $rows,
        '#empty' => $status === NULL
          ? $this->t('No content packages have been imported into this site.')
          : $this->t('No imports with that status.'),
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
   * One job in full, including the per-entity outcome of the apply.
   *
   * The listing can only summarise, and for this feature the summary is
   * routinely not enough: an import completes cleanly having skipped
   * every root it carried, which from the outside is indistinguishable
   * from an import that did nothing at all. The per-item table is where
   * the difference shows — a `skip_absent_deletion` row says the deletion
   * arrived for content this site has never held, which is a correct
   * outcome and a confusing one to hit without being told.
   */
  public function viewJob(string $job_uuid): array {
    $job = $this->jobStore->load($job_uuid);
    if ($job === NULL) {
      throw new NotFoundHttpException();
    }

    $build['#attached']['library'][] = 'system/admin';
    // Job state changes under the reader while a job is processing.
    $build['#cache']['max-age'] = 0;

    $build['summary'] = [
      '#type' => 'table',
      '#header' => [$this->t('Field'), $this->t('Value')],
      '#rows' => $this->summaryRows($job),
    ];

    $items = is_array($job->report['items'] ?? NULL) ? $job->report['items'] : [];
    if ($items !== []) {
      $build['items_heading'] = [
        '#type' => 'html_tag',
        '#tag' => 'h3',
        '#value' => $this->t('Per-entity outcome (@count)', ['@count' => count($items)]),
      ];
      $build['items'] = [
        '#type' => 'table',
        '#header' => [
          $this->t('Entity type'),
          $this->t('UUID'),
          $this->t('Plan status'),
          $this->t('Applied'),
          $this->t('Local ID'),
          $this->t('Detail'),
        ],
        '#rows' => array_map(fn (array $item): array => $this->itemRow($item), $items),
        '#empty' => $this->t('The package carried no entities.'),
      ];
    }

    $blocked = is_array($job->report['blocked_items'] ?? NULL) ? $job->report['blocked_items'] : [];

    if ($blocked !== []) {
      $build['blocked_heading'] = [
        '#type' => 'html_tag',
        '#tag' => 'h3',
        '#value' => $this->t('Why it was refused (@count)', ['@count' => count($blocked)]),
      ];
      $build['blocked'] = $this->blockedTable($blocked);
    }

    $warnings = is_array($job->report['warnings'] ?? NULL) ? $job->report['warnings'] : [];
    if ($warnings !== []) {
      $build['warnings_heading'] = [
        '#type' => 'html_tag',
        '#tag' => 'h3',
        '#value' => $this->t('Warnings (@count)', ['@count' => count($warnings)]),
      ];
      $build['warnings'] = [
        '#theme' => 'item_list',
        '#items' => array_map(static fn ($w): string => (string) $w, $warnings),
      ];
    }

    $build['back'] = [
      '#type' => 'link',
      '#title' => $this->t('‹ Back to the import log'),
      '#url' => Url::fromRoute('content_graph_remote.import_jobs_admin'),
      '#attributes' => ['class' => ['button']],
    ];

    return $build;
  }

  /**
   * The plan items that refused, and the fields behind each conflict.
   *
   * A blocked apply writes nothing, so the per-entity table above is empty
   * and the abort reason names only the first offender. This is where an
   * operator without shell access finds out which entities blocked the
   * package and, for a conflict, exactly which fields disagree.
   *
   * @param list<array<string, mixed>> $blocked
   *   Blocking plan items as they were serialised into the report.
   */
  private function blockedTable(array $blocked): array {
    $rows = [];

    foreach ($blocked as $item) {
      $rows[] = [
        'data' => [
          (string) ($item['entity_type'] ?? '—'),
          ['data' => (string) ($item['uuid'] ?? '—'), 'class' => ['cg-job-uuid']],
          (string) ($item['status'] ?? '—'),
          ['data' => $this->blockedDetail($item)],
        ],
      ];
    }

    return [
      '#type' => 'table',
      '#header' => [
        $this->t('Entity type'),
        $this->t('UUID'),
        $this->t('Status'),
        $this->t('Detail'),
      ],
      '#rows' => $rows,
    ];
  }

  /**
   * One blocking item's explanation, including its field differences.
   *
   * @param array<string, mixed> $item
   *   A blocking plan item.
   */
  private function blockedDetail(array $item): array {
    $reason = (string) ($item['reason'] ?? '');
    $diff = $item['detail']['diff'] ?? [];

    if (!is_array($diff) || $diff === []) {
      return ['#plain_text' => $reason !== '' ? $reason : ($item['status'] ?? '')];
    }

    $lines = [];

    foreach ($diff as $entry) {
      // Hash-affecting fields are the ones that caused the conflict;
      // the rest differ without being the reason, and saying so stops a
      // changed timestamp reading like the problem.
      $lines[] = $this->t('@field: incoming @packaged / here @target@aside', [
        '@field' => (string) ($entry['field'] ?? '?'),
        '@packaged' => !empty($entry['redacted']) ? '(redacted)' : (string) ($entry['packaged'] ?? '—'),
        '@target' => !empty($entry['redacted']) ? '(redacted)' : (string) ($entry['target'] ?? '—'),
        '@aside' => empty($entry['affects_hash']) ? ' (not part of the comparison)' : '',
      ]);
    }

    return [
      'reason' => ['#plain_text' => $reason],
      'fields' => [
        '#theme' => 'item_list',
        '#items' => $lines,
      ],
    ];
  }

  /**
   * The job's own metadata, as label/value rows.
   */
  private function summaryRows(ImportJob $job): array {
    $rows = [
      [$this->t('Job UUID'), $job->jobUuid],
      [$this->t('Status'), $job->status->value],
      [$this->t('Package'), $job->report['package_uuid'] ?? '—'],
      [$this->t('Size'), number_format($job->packageSize / 1024, 1) . ' KB'],
      [$this->t('Pushed by (local account)'), $job->receivedByUid !== NULL ? (string) $job->receivedByUid : '—'],
      [$this->t('Operator (source uuid)'), $job->operatorUuid ?? '—'],
      [$this->t('Note'), $job->note ?? '—'],
      [$this->t('Received'), date('Y-m-d H:i:s', $job->receivedAt)],
      [
        $this->t('Duration'),
        $job->startedAt !== NULL
          ? $this->humanDuration(($job->completedAt ?? $this->time->getCurrentTime()) - $job->startedAt)
          : '—',
      ],
      [$this->t('Attempts'), (string) $job->attemptCount],
    ];

    if ($job->failureKind !== NULL) {
      $rows[] = [$this->t('Failure kind'), $job->failureKind];
    }
    if (isset($job->report['abort_reason']) && is_string($job->report['abort_reason']) && $job->report['abort_reason'] !== '') {
      $rows[] = [$this->t('Abort reason'), $job->report['abort_reason']];
    }
    // Whether a failure took its writes with it decides whether anything
    // needs undoing by hand, so it is worth stating rather than implying.
    if (!empty($job->report['rolled_back'])) {
      $rows[] = [$this->t('Rolled back'), $this->t('Yes — no content from this package was kept.')];
    }

    return $rows;
  }

  /**
   * One per-entity row from the apply report.
   *
   * @param array<string, mixed> $item
   *   An ApplyItemResult as it was serialised into the report.
   */
  private function itemRow(array $item): array {
    $status = (string) ($item['status'] ?? '');
    $detail = (string) ($item['error'] ?? '');
    if ($detail === '') {
      $warnings = is_array($item['warnings'] ?? NULL) ? $item['warnings'] : [];
      $detail = implode(' · ', array_map(static fn ($w): string => (string) $w, $warnings));
    }
    // A status the applier deliberately declined to act on reads as a
    // silent no-op otherwise, which is the case people report as a bug.
    if ($detail === '' && str_starts_with($status, 'skip')) {
      $detail = (string) $this->t('Nothing to do for this entity.');
    }
    // A blocking status is why the whole package was refused, so it needs
    // to say more than its own name. Conflict is the one that gets hit:
    // the target's copy has been edited directly, so it matches neither
    // the package nor the last state imported, and overwriting it would
    // discard someone's work.
    if ($detail === '' && $status === 'conflict') {
      $detail = (string) $this->t("The copy here differs from the state recorded at the last import, so applying would discard whatever changed. Re-import once the difference is accounted for.");
    }

    return [
      'data' => [
        (string) ($item['entity_type'] ?? '—'),
        ['data' => (string) ($item['uuid'] ?? '—'), 'class' => ['cg-job-uuid']],
        $status,
        empty($item['success']) ? $this->t('no') : $this->t('yes'),
        (string) ($item['entity_id'] ?? '—'),
        $detail !== '' ? ['data' => ['#plain_text' => $detail]] : '—',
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
    return [
      'data' => [
        [
          'data' => Link::fromTextAndUrl(
            $job->jobUuid,
            Url::fromRoute('content_graph_remote.import_job_detail', ['job_uuid' => $job->jobUuid]),
          )->toRenderable(),
          'class' => ['cg-job-uuid'],
        ],
        $job->status->value,
        ['data' => $this->pushedBy($job)],
        $sizeKB,
        $age,
        $duration,
        ['data' => $this->outcome($job)],
      ],
    ];
  }

  /**
   * Who pushed this package, as far as this site can tell.
   *
   * Two different facts, and the useful one is the second. `operator_uuid`
   * is audit-only and travels from the source, so it identifies an account
   * on *that* site and often resolves to nothing here. `received_by_uid`
   * is the local account the push authenticated as, which this site
   * established itself and can therefore vouch for — it is the answer to
   * "who was allowed to write this".
   *
   * Both are shown when they differ, because a package built by one person
   * and pushed with another's credentials is worth being able to see.
   */
  private function pushedBy(ImportJob $job): array {
    $parts = [];
    if ($job->receivedByUid !== NULL && $job->receivedByUid > 0) {
      $account = $this->entityTypeManager->getStorage('user')->load($job->receivedByUid);
      $parts[] = $account !== NULL
        ? $account->label() . ' (' . $job->receivedByUid . ')'
        : 'uid ' . $job->receivedByUid;
    }
    if ($job->operatorUuid !== NULL && $job->operatorUuid !== '') {
      // Shortened: the full uuid is on the detail page and would dominate
      // the row here.
      $parts[] = 'source: ' . substr($job->operatorUuid, 0, 8);
    }
    return ['#plain_text' => $parts === [] ? '—' : implode(' · ', $parts)];
  }

  /**
   * What happened to a job, in as much detail as it recorded.
   *
   * A failure kind alone ("preflight_failed") says which stage refused
   * and nothing about why, which leaves the operator back on the command
   * line. The applier already writes a reason into the report; surfacing
   * it here is what makes this a log worth keeping rather than a list of
   * red rows.
   *
   * @return array
   *   A render array, so the reason can be escaped and de-emphasised
   *   without the caller building markup.
   */
  private function outcome(ImportJob $job): array {
    if ($job->status === ImportJobStatus::Processing) {
      return ['#plain_text' => sprintf('processing (%d/%d)', $job->progressCurrent, $job->progressTotal)];
    }

    if ($job->status === ImportJobStatus::Failed) {
      $reason = '';
      foreach (['abort_reason', 'error', 'message'] as $key) {
        if (isset($job->report[$key]) && is_string($job->report[$key]) && $job->report[$key] !== '') {
          $reason = $job->report[$key];
          break;
        }
      }
      // Plain text, like every other cell. This started as a bold kind
      // over a small reason, which made the longest and most important
      // message on the page the hardest one to read.
      $kind = $job->failureKind ?? 'unknown';
      return ['#plain_text' => $reason === '' ? $kind : $kind . ': ' . $reason];
    }

    // Completed: what it actually wrote is more use than the word
    // "completed", which the status column already says.
    $counts = $job->report['counts'] ?? NULL;
    if (is_array($counts) && $counts !== []) {
      $parts = [];
      foreach ($counts as $key => $value) {
        if (is_scalar($value) && (int) $value !== 0) {
          $parts[] = $key . ': ' . $value;
        }
      }
      if ($parts !== []) {
        return ['#plain_text' => implode(', ', $parts)];
      }
    }
    return ['#plain_text' => $job->status->value];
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
