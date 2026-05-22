<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

/**
 * Audit log of every entity an import has written on the target.
 *
 * The planner reads from it to detect divergence: if the target's
 * current content_hash differs from `last_imported_hash`, the target
 * was edited independently after the last import. That triggers a
 * `conflict` status instead of `create_revision`.
 *
 * The applier writes to it after each successful entity apply so the
 * record stays current as packages land.
 */
interface ImportLogInterface {

  /**
   * Returns the most recently recorded hash for an entity, or NULL.
   */
  public function getLastImportedHash(string $entityType, string $uuid): ?string;

  /**
   * Upserts the import log for one entity.
   */
  public function record(
    string $entityType,
    string $uuid,
    string $importedHash,
    string $packageUuid,
    ?string $operatorUuid,
    string $status,
    int $importedAt,
  ): void;

}
