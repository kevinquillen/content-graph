<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

/**
 * Result of an import dry-run.
 *
 * Carries every plan item, the preflight findings, the package
 * validator's errors and warnings, and a derived `canApply` flag that
 * is TRUE only when every input is acceptable to the applier. The
 * applier refuses to run otherwise.
 *
 * Conflict detection ("target changed independently since a previous
 * import") is reserved for a future commit that wires an import log;
 * until then the plan emits create_revision for any hash mismatch.
 */
final readonly class ImportPlan {

  /**
   * Constructs an ImportPlan.
   *
   * @param string $packageUuid
   *   The packaged manifest's package_uuid; carried for audit trails.
   * @param list<ImportPlanItem> $items
   *   The per-entity plan items.
   * @param array{passed: bool, findings: list<array{code: string, message: string}>} $preflight
   *   The structural preflight outcome.
   * @param array{valid: bool, errors: list<string>, warnings: list<string>} $validation
   *   The package validator outcome.
   */
  public function __construct(
    public string $packageUuid,
    public array $items,
    public array $preflight,
    public array $validation,
  ) {
  }

  /**
   * Whether the applier may run this plan.
   *
   * False if validation failed, preflight failed, or any item carries a
   * blocking status.
   */
  public function canApply(): bool {
    if (!$this->validation['valid']) {
      return FALSE;
    }
    if (!$this->preflight['passed']) {
      return FALSE;
    }
    foreach ($this->items as $item) {
      if ($item->status->isBlocking()) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Counts plan items grouped by status value.
   *
   * @return array<string, int>
   *   Map of status value => count of items in that status.
   */
  public function countsByStatus(): array {
    $counts = [];
    foreach ($this->items as $item) {
      $value = $item->status->value;
      $counts[$value] = ($counts[$value] ?? 0) + 1;
    }
    ksort($counts);
    return $counts;
  }

  /**
   * Renders the plan as a structured array suitable for JSON output.
   *
   * @return array<string, mixed>
   *   The plan data keyed by field name.
   */
  public function toArray(): array {
    return [
      'package_uuid' => $this->packageUuid,
      'can_apply' => $this->canApply(),
      'counts' => $this->countsByStatus(),
      'items' => array_map(static fn (ImportPlanItem $i): array => $i->toArray(), $this->items),
      'validation' => $this->validation,
      'preflight' => $this->preflight,
    ];
  }

}
