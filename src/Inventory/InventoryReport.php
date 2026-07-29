<?php

declare(strict_types=1);

namespace Drupal\content_graph\Inventory;

/**
 * Full inventory report for one page builder.
 *
 * Carries an ordered list of sections plus top-level metadata
 * (builder id + label) that both rendering surfaces use for the
 * page/output heading. Renderer-agnostic data; the drush command
 * + UI controller each project this onto their respective output.
 */
final readonly class InventoryReport {

  /**
   * Constructs an inventory report.
   *
   * @param string $builderId
   *   One of the supported builder ids: layout_builder, paragraphs,
   *   site_studio, canvas.
   * @param string $builderLabel
   *   Operator-facing label, e.g. "Site Studio (Cohesion)".
   * @param list<InventorySection> $sections
   *   Ordered list of inventory tables.
   */
  public function __construct(
    public string $builderId,
    public string $builderLabel,
    public array $sections,
  ) {
  }

}
