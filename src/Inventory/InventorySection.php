<?php

declare(strict_types=1);

namespace Drupal\content_graph\Inventory;

/**
 * One block of inventory output: a titled table with optional summary prose.
 *
 * Both the Drush command and the UI controller render these
 * identically — the drush command emits a CLI Table, the
 * controller emits a Drupal #type=table render array. Same data
 * underneath, two surfaces.
 *
 * Sections are deliberately flat (no nesting) so rendering stays
 * trivial in both surfaces. Multi-table reports compose by
 * concatenating multiple sections in the parent InventoryReport.
 */
final readonly class InventorySection {

  /**
   * Constructs an inventory section.
   *
   * @param string $title
   *   Section heading, e.g. "componentIds in use (frequency)".
   * @param list<string> $headers
   *   Column headers for the table.
   * @param list<list<string|int>> $rows
   *   Table body rows. Empty list renders as "none" in both
   *   surfaces.
   * @param string|null $summary
   *   Optional one-line prose summary rendered above the table,
   *   e.g. "27 distinct components in use; 5 orphans".
   */
  public function __construct(
    public string $title,
    public array $headers,
    public array $rows,
    public ?string $summary = NULL,
  ) {
  }

  /**
   * Returns TRUE when the section has no data.
   */
  public function isEmpty(): bool {
    return $this->rows === [];
  }

}
