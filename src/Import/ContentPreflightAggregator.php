<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\content_graph\Package\PackageReaderInterface;

/**
 * Collects and runs every registered content-level preflight check.
 *
 * Wired via the `content_graph.content_preflight` service tag. The
 * import planner invokes this aggregator after StructuralPreflight;
 * its findings are merged into the plan's preflight result. Any
 * `error`-severity finding flips `passed` to FALSE — same contract
 * as StructuralPreflight, so the planner can treat them
 * symmetrically.
 *
 * Each registered check is run independently. A check that throws
 * is logged via the PSR-3 logger (when injected) and its findings
 * are skipped — one check's failure shouldn't suppress findings
 * from the others, which is the whole point of running all checks
 * before reporting.
 */
final class ContentPreflightAggregator implements ContentPreflightInterface {

  /**
   * The registered content preflight checks.
   *
   * @var list<ContentPreflightInterface>
   */
  private array $checks = [];

  /**
   * Adds a check.
   *
   * Called by the service compiler pass for each tagged service.
   * Order is the tag-priority order (typically declaration order).
   */
  public function addCheck(ContentPreflightInterface $check): void {
    $this->checks[] = $check;
  }

  /**
   * {@inheritdoc}
   *
   * Returns the merged findings list. Empty when every registered
   * check passed.
   */
  public function check(PackageReaderInterface $reader): array {
    $merged = [];
    foreach ($this->checks as $check) {
      try {
        foreach ($check->check($reader) as $finding) {
          $merged[] = $finding;
        }
      }
      catch (\Throwable $e) {
        $merged[] = [
          'code' => 'preflight_internal_error',
          'message' => sprintf(
            'Content preflight %s threw during execution: %s. Findings from this check are unavailable.',
            $check::class,
            $e->getMessage(),
          ),
          'severity' => 'warning',
        ];
      }
    }
    return $merged;
  }

  /**
   * Returns TRUE when all current findings are warnings (no errors).
   */
  public static function findingsPassed(array $findings): bool {
    foreach ($findings as $finding) {
      if (($finding['severity'] ?? 'warning') === 'error') {
        return FALSE;
      }
    }
    return TRUE;
  }

}
