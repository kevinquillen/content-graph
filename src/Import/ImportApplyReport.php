<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

/**
 * Aggregate report returned from ImportApplier::apply().
 */
final readonly class ImportApplyReport {

  /**
   * Constructs an ImportApplyReport.
   *
   * @param string $packageUuid
   *   The packaged manifest's package_uuid.
   * @param bool $started
   *   Whether the applier began writing entities.
   * @param bool $completed
   *   Whether the apply ran to completion without aborting.
   * @param list<ApplyItemResult> $items
   *   The per-item apply results.
   * @param list<string> $warnings
   *   Warnings collected across the whole apply.
   * @param string|null $abortReason
   *   The reason the apply aborted, or NULL when it completed.
   * @param bool $rolledBack
   *   Whether applied entities were rolled back after a failure.
   * @param list<array<string, mixed>> $blockedItems
   *   Plan items that refused, in array form, when the plan could not be
   *   applied at all. Empty otherwise. A blocked apply writes nothing, so
   *   without these the report records that a package was refused but not
   *   which entities did it, or why.
   */
  public function __construct(
    public string $packageUuid,
    public bool $started,
    public bool $completed,
    public array $items,
    public array $warnings,
    public ?string $abortReason = NULL,
    public bool $rolledBack = FALSE,
    public array $blockedItems = [],
  ) {
  }

  /**
   * Counts items grouped by their apply outcome.
   *
   * @return array<string, int>
   *   Map of outcome (created, revised, skipped, failed) to count.
   */
  public function countsBySuccess(): array {
    $counts = ['created' => 0, 'revised' => 0, 'skipped' => 0, 'failed' => 0];
    foreach ($this->items as $item) {
      if (!$item->success) {
        $counts['failed']++;
        continue;
      }
      $counts[match ($item->status) {
        PlanItemStatus::Create => 'created',
        PlanItemStatus::CreateRevision => 'revised',
        PlanItemStatus::SkipIdentical => 'skipped',
        default => 'failed',
      }]++;
    }
    return $counts;
  }

  /**
   * Returns the report as an associative array.
   */
  public function toArray(): array {
    return [
      'package_uuid' => $this->packageUuid,
      'started' => $this->started,
      'completed' => $this->completed,
      'rolled_back' => $this->rolledBack,
      'abort_reason' => $this->abortReason,
      'counts' => $this->countsBySuccess(),
      'warnings' => $this->warnings,
      'items' => array_map(static fn (ApplyItemResult $r): array => $r->toArray(), $this->items),
      // The plan items that refused, in array form. A blocked apply writes
      // nothing, so `items` is empty and the abort reason names only the
      // first offender — without these the admin log can say a package was
      // refused but not which entities did it or why.
      'blocked_items' => $this->blockedItems,
    ];
  }

}
