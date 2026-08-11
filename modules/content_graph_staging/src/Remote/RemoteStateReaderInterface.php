<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Remote;

use Drupal\content_graph_staging\StagingDestinationInterface;

/**
 * Reads one entity's projection row from a destination.
 *
 * Separated from the comparator so the comparison logic can be
 * exercised without a network, and so a caching or queued reader can
 * be substituted later without touching what consumes it.
 */
interface RemoteStateReaderInterface {

  /**
   * Fetches a destination's projection row for one entity.
   *
   * @param \Drupal\content_graph_staging\StagingDestinationInterface $destination
   *   The destination to read from.
   * @param string $entityType
   *   The entity type ID.
   * @param string $uuid
   *   The uuid, which is the identity both sides agree on.
   *
   * @return array{status: string, row?: array<string, mixed>, message?: string}
   *   `status` is one of ok, absent, denied, forbidden, misconfigured,
   *   error. Only `ok` carries a row.
   */
  public function fetch(StagingDestinationInterface $destination, string $entityType, string $uuid): array;

}
