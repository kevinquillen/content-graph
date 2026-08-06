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
   *
   * Which direction it was is deliberately not stored. The dispatch
   * packages the entity as it stands when the dispatch runs, so what
   * travels is the current state, not the transition that produced it —
   * an entity trashed and restored twice between dispatches sends once,
   * as whatever it now is. Recording the direction would create a second
   * answer to that question that could disagree with the entity itself.
   */
  public function record(EntityInterface $entity): int {
    if ($entity->uuid() === NULL) {
      return 0;
    }
    return (int) $this->database->insert('content_graph_staging_trash_change')
      ->fields([
        'entity_type' => $entity->getEntityTypeId(),
        'uuid' => (string) $entity->uuid(),
        'changed_at' => $this->time->getCurrentTime(),
      ])
      ->execute();
  }

  /**
   * Returns the current entities changed since this destination's cursor.
   *
   * Rows collapse per entity: what the dispatch needs is one root per
   * changed entity, and the package carries whatever state that entity is
   * in now.
   *
   * An entity that no longer loads is dropped, and the cursor still
   * advances past it. That is purge: emptying the trash hard-deletes, and
   * hard deletion deliberately does not promote — the source cannot see
   * what a target references, and Drupal has no referential integrity on
   * entity references to protect it. The row is consumed rather than left
   * to be retried forever against something that will never come back.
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
    // keys(), not key(). The singular form takes a field name and a value
    // and asserts the name is a string, so passing it a map fails on an
    // assertion rather than on anything legible.
    $this->database->merge('content_graph_staging_trash_cursor')
      ->keys(['destination_id' => $destinationId])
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
