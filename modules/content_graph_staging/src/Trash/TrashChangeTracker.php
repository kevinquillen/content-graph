<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Trash;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\content_graph\TrashAwareLoader;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Entity\EntityInterface;

/**
 * Records Trash transitions and resolves those pending per destination.
 */
final readonly class TrashChangeTracker {

  public function __construct(
    private Connection $database,
    private TimeInterface $time,
    private TrashAwareLoader $loader,
  ) {
  }

  /**
   * Appends a Trash or restore transition to the outbox.
   */
  public function record(EntityInterface $entity, string $state): int {
    if (!in_array($state, ['trashed', 'live'], TRUE) || $entity->uuid() === NULL) {
      return 0;
    }
    return (int) $this->database->insert('content_graph_staging_trash_change')
      ->fields([
        'entity_type' => $entity->getEntityTypeId(),
        'uuid' => (string) $entity->uuid(),
        'state' => $state,
        'changed_at' => $this->time->getCurrentTime(),
      ])
      ->execute();
  }

  /**
   * Returns the current entities changed since this destination's cursor.
   */
  public function pending(string $destinationId): TrashChangeSet {
    $cursor = $this->cursor($destinationId);
    $rows = $this->database->select('content_graph_staging_trash_change', 'c')
      ->fields('c', ['id', 'entity_type', 'uuid'])
      ->condition('id', $cursor, '>')
      ->orderBy('id', 'ASC')
      ->execute()
      ->fetchAll(FetchAs::Associative);
    if ($rows === []) {
      return new TrashChangeSet([], $cursor, 0);
    }

    $latest = [];
    $upperBound = $cursor;
    foreach ($rows as $row) {
      $upperBound = max($upperBound, (int) $row['id']);
      $latest[(string) $row['entity_type']][(string) $row['uuid']] = (string) $row['uuid'];
    }

    $roots = [];
    foreach ($latest as $entityType => $uuids) {
      try {
        $entities = $this->loader->loadByUuids($entityType, array_values($uuids));
      }
      catch (\Throwable) {
        continue;
      }
      foreach ($entities as $uuid => $entity) {
        $roots[] = ['entity_type' => $entityType, 'uuid' => (string) $uuid];
      }
    }
    return new TrashChangeSet($roots, $upperBound, count($rows));
  }

  /**
   * Number of current entity roots pending for a destination.
   */
  public function pendingCount(string $destinationId): int {
    return count($this->pending($destinationId)->roots);
  }

  /**
   * Advances a destination cursor monotonically after remote completion.
   */
  public function acknowledge(string $destinationId, int $upperBound): void {
    if ($upperBound <= 0) {
      return;
    }
    $this->database->merge('content_graph_staging_trash_cursor')
      ->key(['destination_id' => $destinationId])
      ->fields([
        'last_change_id' => max($this->cursor($destinationId), $upperBound),
        'acknowledged_at' => $this->time->getCurrentTime(),
      ])
      ->execute();
  }

  /**
   * Current acknowledged sequence for a destination.
   */
  public function cursor(string $destinationId): int {
    return (int) ($this->database->select('content_graph_staging_trash_cursor', 'c')
      ->fields('c', ['last_change_id'])
      ->condition('destination_id', $destinationId)
      ->execute()
      ->fetchField() ?: 0);
  }

}
