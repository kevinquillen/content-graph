<?php

declare(strict_types=1);

namespace Drupal\content_graph\Controller;

use Drupal\content_graph\Import\Async\ImportJob;
use Drupal\content_graph\Import\Async\ImportJobStatus;
use Drupal\content_graph\Import\Async\ImportJobStoreInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Lists the import jobs this site has received, and why they failed.
 *
 * The target-side counterpart to the dispatch log. A dispatch log answers
 * "what did we send"; this answers "what arrived and what happened to it",
 * which is the question asked when someone reports that a promotion did
 * not appear. Until now that was only answerable over Drush, which the
 * person noticing usually cannot run.
 *
 * Deliberately read-only. Retrying an import means re-sending from the
 * source, because the package is the source's artefact and the target's
 * copy is swept off disk on its own schedule; offering a retry here would
 * work only inside that window and fail confusingly outside it.
 */
final class ImportJobLogController extends ControllerBase {

  /**
   * How many jobs one page shows.
   */
  private const PAGE_SIZE = 50;

  public function __construct(
    private readonly ImportJobStoreInterface $jobStore,
    private readonly DateFormatterInterface $dateFormatter,
    private readonly RequestStack $requestStack,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(ImportJobStoreInterface::class),
      $container->get('date.formatter'),
      $container->get('request_stack'),
    );
  }

  /**
   * Renders the import job listing.
   */
  public function listJobs(): array {
    $request = $this->requestStack->getCurrentRequest();
    $statusFilter = (string) $request->query->get('status', '');
    $page = max(0, (int) $request->query->get('page', 0));

    // Filtered in PHP rather than SQL because the store's listing API is
    // status-agnostic, and one page of rows is a trivial amount to sift.
    // Fetching a page wider than the page size keeps a filtered view from
    // looking empty just because the first 50 rows were all successes.
    $jobs = $this->jobStore->listAll(
      $statusFilter === '' ? self::PAGE_SIZE : self::PAGE_SIZE * 4,
      $page * self::PAGE_SIZE,
    );
    if ($statusFilter !== '') {
      $jobs = array_values(array_filter(
        $jobs,
        static fn ($job): bool => $job->status->value === $statusFilter,
      ));
      $jobs = array_slice($jobs, 0, self::PAGE_SIZE);
    }

    $build['filter'] = $this->filterForm($statusFilter);

    $rows = [];
    foreach ($jobs as $job) {
      $rows[] = [
        'data' => [
          ['data' => $job->jobUuid, 'style' => 'font-family:monospace;font-size:0.85em'],
          ['data' => $this->statusCell($job->status)],
          ['data' => $job->note ?: '—'],
          ['data' => $this->outcomeCell($job)],
          ['data' => $this->dateFormatter->format($job->receivedAt, 'short')],
          [
            'data' => $job->completedAt !== NULL
              ? $this->dateFormatter->formatInterval(max(0, $job->completedAt - ($job->startedAt ?? $job->receivedAt)))
              : '—',
          ],
        ],
      ];
    }

    $build['table'] = [
      '#type' => 'table',
      '#header' => [
        new TranslatableMarkup('Job'),
        new TranslatableMarkup('Status'),
        new TranslatableMarkup('Note'),
        new TranslatableMarkup('Outcome'),
        new TranslatableMarkup('Received'),
        new TranslatableMarkup('Duration'),
      ],
      '#rows' => $rows,
      '#empty' => $statusFilter === ''
        ? new TranslatableMarkup('No import jobs have been received on this site.')
        : new TranslatableMarkup('No import jobs with that status.'),
    ];

    // Hand-rolled rather than a pager element, because the store paginates
    // by offset and does not report a total. Showing "next" only when a
    // full page came back is honest about not knowing how many follow.
    $build['more'] = [
      '#type' => 'container',
      'prev' => $page > 0 ? [
        '#type' => 'link',
        '#title' => new TranslatableMarkup('‹ Newer'),
        '#url' => $this->pageUrl($statusFilter, $page - 1),
        '#attributes' => ['class' => ['button']],
      ] : [],
      'next' => count($jobs) === self::PAGE_SIZE ? [
        '#type' => 'link',
        '#title' => new TranslatableMarkup('Older ›'),
        '#url' => $this->pageUrl($statusFilter, $page + 1),
        '#attributes' => ['class' => ['button']],
      ] : [],
    ];

    return $build;
  }

  /**
   * The status filter, as plain links rather than a form.
   *
   * A GET form for one enum is more markup than it earns; links keep the
   * filtered view bookmarkable and shareable, which is what someone
   * chasing a failure actually wants to paste into a ticket.
   */
  private function filterForm(string $active): array {
    $options = [
      '' => new TranslatableMarkup('All'),
      ImportJobStatus::Queued->value => new TranslatableMarkup('Queued'),
      ImportJobStatus::Processing->value => new TranslatableMarkup('Processing'),
      ImportJobStatus::Completed->value => new TranslatableMarkup('Completed'),
      ImportJobStatus::Failed->value => new TranslatableMarkup('Failed'),
    ];

    $links = [];
    foreach ($options as $value => $label) {
      $links[] = $value === $active
        ? ['#markup' => '<strong>' . $label . '</strong>']
        : [
          '#type' => 'link',
          '#title' => $label,
          '#url' => $this->pageUrl((string) $value, 0),
        ];
      $links[] = ['#markup' => ' · '];
    }
    array_pop($links);

    return ['#type' => 'container', 'links' => $links];
  }

  /**
   * Status as a coloured badge, so a failure is visible while scrolling.
   */
  private function statusCell(ImportJobStatus $status): array {
    $colour = match ($status) {
      ImportJobStatus::Completed => '#1a7f37',
      ImportJobStatus::Failed => '#c00',
      ImportJobStatus::Processing => '#8a6d00',
      default => '#555',
    };
    return [
      '#markup' => sprintf(
        '<span style="color:%s;font-weight:bold">%s</span>',
        $colour,
        $status->value,
      ),
    ];
  }

  /**
   * What happened: the failure reason, or what a success wrote.
   *
   * The two share a column because they answer the same question and only
   * one of them is ever populated. A failure gets its kind and the abort
   * reason the applier recorded, which is the detail that makes a job log
   * worth keeping rather than just a list of red rows.
   */
  private function outcomeCell(ImportJob $job): array {
    if ($job->status === ImportJobStatus::Failed) {
      $detail = '';
      foreach (['abort_reason', 'error', 'message'] as $key) {
        if (isset($job->report[$key]) && is_string($job->report[$key])) {
          $detail = $job->report[$key];
          break;
        }
      }
      return [
        '#markup' => sprintf(
          '<strong>%s</strong>%s',
          $job->failureKind ?? 'unknown',
          $detail !== '' ? '<br><span style="font-size:0.85em">' . htmlspecialchars($detail, ENT_QUOTES) . '</span>' : '',
        ),
      ];
    }

    $counts = $job->report['counts'] ?? NULL;
    if (is_array($counts) && $counts !== []) {
      $parts = [];
      foreach ($counts as $key => $value) {
        if (is_scalar($value)) {
          $parts[] = $key . ': ' . $value;
        }
      }
      if ($parts !== []) {
        return ['#markup' => '<span style="font-size:0.85em">' . htmlspecialchars(implode(', ', $parts), ENT_QUOTES) . '</span>'];
      }
    }

    if ($job->progressTotal > 0) {
      return ['#markup' => sprintf('%d / %d', $job->progressCurrent, $job->progressTotal)];
    }
    return ['#markup' => '—'];
  }

  /**
   * URL for one filter and page combination.
   */
  private function pageUrl(string $status, int $page): Url {
    $query = [];
    if ($status !== '') {
      $query['status'] = $status;
    }
    if ($page > 0) {
      $query['page'] = $page;
    }
    return Url::fromRoute('content_graph.import_jobs', [], ['query' => $query]);
  }

}
