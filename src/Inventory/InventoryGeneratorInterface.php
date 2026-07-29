<?php

declare(strict_types=1);

namespace Drupal\content_graph\Inventory;

/**
 * Generates page-builder inventory reports from the graph projection.
 *
 * Shared by the Drush command (`content-graph:inventory`) and the
 * UI controller (`/admin/config/content-graph/inventory`). Each
 * surface picks a builder, calls generate() (after isAvailable()
 * confirms the underlying Drupal module is installed), and
 * renders the resulting InventoryReport.
 *
 * Pure read against `content_graph_entity` + entity storage. Safe
 * to run on production sites; touches no edges, no writes.
 */
interface InventoryGeneratorInterface {

  /**
   * Returns the supported builders as id → operator label.
   *
   * @return array<string, string>
   *   Operator labels keyed by builder ID.
   */
  public function getSupportedBuilders(): array;

  /**
   * Returns TRUE when the Drupal module backing this builder is installed.
   *
   * The drush command and UI controller each use this to refuse cleanly
   * rather than producing empty reports.
   */
  public function isAvailable(string $builderId): bool;

  /**
   * Generates the inventory report for one builder.
   *
   * Caller MUST have verified isAvailable() first; this method
   * doesn't double-check — it'd just produce a confusing empty
   * report if invoked for a missing module.
   *
   * @throws \InvalidArgumentException
   *   When $builderId isn't one of getSupportedBuilders().
   */
  public function generate(string $builderId): InventoryReport;

}
