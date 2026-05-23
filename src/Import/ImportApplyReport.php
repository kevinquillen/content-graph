<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

/**
 * Aggregate report returned from ImportApplier::apply().
 */
final readonly class ImportApplyReport {

  /**
   * @param list<ApplyItemResult> $items
   * @param list<string> $warnings
   */
  public function __construct(
    public string $packageUuid,
    public bool $started,
    public bool $completed,
    public array $items,
    public array $warnings,
    public ?string $abortReason = NULL,
    public bool $rolledBack = FALSE,
  ) {
  }

  /**
   * @return array<string, int>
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
   *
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
    ];
  }

}
