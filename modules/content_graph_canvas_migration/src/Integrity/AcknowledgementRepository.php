<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Integrity;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;

/**
 * Database-backed acknowledgement repository.
 *
 * Uses Drupal's merge query for upsert semantics: re-acknowledging
 * an already-acknowledged signature updates the timestamp and note
 * rather than creating a duplicate row. The unique key on
 * `signature` enforces this at the schema level.
 */
final readonly class AcknowledgementRepository implements AcknowledgementRepositoryInterface {

  private const string TABLE = 'canvas_migration_acknowledgement';

  public function __construct(
    private Connection $database,
    private TimeInterface $time,
  ) {
  }

  public function acknowledge(string $signature, int $uid, ?string $note = NULL): Acknowledgement {
    $now = $this->time->getCurrentTime();
    $this->database->merge(self::TABLE)
      ->key('signature', $signature)
      ->fields([
        'acknowledged_by_uid' => $uid,
        'acknowledged_at' => $now,
        'note' => $note,
      ])
      ->execute();
    return new Acknowledgement(
      signature: $signature,
      acknowledgedByUid: $uid,
      acknowledgedAt: $now,
      note: $note,
    );
  }

  public function revoke(string $signature): void {
    $this->database->delete(self::TABLE)
      ->condition('signature', $signature)
      ->execute();
  }

  public function isAcknowledged(string $signature): bool {
    $count = $this->database->select(self::TABLE, 'a')
      ->condition('signature', $signature)
      ->countQuery()
      ->execute()
      ->fetchField();
    return (int) $count > 0;
  }

  public function get(string $signature): ?Acknowledgement {
    $row = $this->database->select(self::TABLE, 'a')
      ->fields('a', ['signature', 'acknowledged_by_uid', 'acknowledged_at', 'note'])
      ->condition('signature', $signature)
      ->execute()
      ->fetchAssoc();
    if (!is_array($row) || $row === []) {
      return NULL;
    }
    return $this->hydrate($row);
  }

  public function acknowledgedSet(array $signatures): array {
    if ($signatures === []) {
      return [];
    }
    $rows = $this->database->select(self::TABLE, 'a')
      ->fields('a', ['signature'])
      ->condition('signature', $signatures, 'IN')
      ->execute()
      ->fetchCol();
    $set = [];
    foreach ($rows as $sig) {
      $set[(string) $sig] = TRUE;
    }
    return $set;
  }

  public function all(): array {
    $rows = $this->database->select(self::TABLE, 'a')
      ->fields('a', ['signature', 'acknowledged_by_uid', 'acknowledged_at', 'note'])
      ->orderBy('acknowledged_at', 'DESC')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    return array_map(fn (array $row): Acknowledgement => $this->hydrate($row), $rows);
  }

  /**
   * @param array<string, mixed> $row
   */
  private function hydrate(array $row): Acknowledgement {
    return new Acknowledgement(
      signature: (string) $row['signature'],
      acknowledgedByUid: (int) $row['acknowledged_by_uid'],
      acknowledgedAt: (int) $row['acknowledged_at'],
      note: $row['note'] !== NULL ? (string) $row['note'] : NULL,
    );
  }

}
