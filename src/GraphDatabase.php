<?php

declare(strict_types=1);

namespace Drupal\content_graph;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\ConnectionNotDefinedException;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\Statement\FetchAs;

/**
 * Provides access to the content graph database connection.
 */
final class GraphDatabase implements GraphDatabaseInterface {

  public const TABLES = [
    'content_graph_edge',
    'content_graph_asset',
    'content_graph_revision',
    'content_graph_snapshot',
    'content_graph_entity',
  ];

  /**
   * The resolved graph database connection.
   */
  private ?Connection $connection = NULL;

  /**
   * Returns the content graph database connection.
   *
   * @return \Drupal\Core\Database\Connection
   *   The content_graph connection, or default connection in test/local
   *   contexts where no sidecar connection is configured.
   */
  public function connection(): Connection {
    if ($this->connection) {
      return $this->connection;
    }

    try {
      $this->connection = Database::getConnection('default', 'content_graph');
    }
    catch (ConnectionNotDefinedException) {
      $this->connection = Database::getConnection();
    }
    return $this->connection;
  }

  /**
   * Truncates all content graph tables.
   */
  public function truncate(): void {
    foreach (self::TABLES as $table) {
      if ($this->connection()->schema()->tableExists($table)) {
        $this->connection()->truncate($table)->execute();
      }
    }
  }

  /**
   * Upserts a row by key fields.
   *
   * @param string $table
   *   The graph table name.
   * @param array $keys
   *   The merge key fields.
   * @param array $fields
   *   The insert/update fields.
   */
  public function upsert(string $table, array $keys, array $fields): void {
    $this->connection()->merge($table)
      ->keys($keys)
      ->fields($fields)
      ->execute();
  }

  /**
   * Loads rows from a graph table.
   *
   * @param string $table
   *   The graph table name.
   * @param array $conditions
   *   Equality conditions keyed by field name.
   * @param array $order
   *   Sort directions keyed by field name.
   *
   * @return array
   *   Matching rows as associative arrays.
   */
  public function rows(string $table, array $conditions = [], array $order = []): array {
    $query = $this->connection()->select($table, 't')->fields('t');
    foreach ($conditions as $field => $value) {
      $query->condition($field, $value);
    }
    foreach ($order as $field => $direction) {
      $query->orderBy($field, $direction);
    }
    return $query->execute()->fetchAll(FetchAs::Associative);
  }

  /**
   * {@inheritdoc}
   */
  public function iterate(
    string $table,
    array $conditions = [],
    array $order = [],
    int $pageSize = 1000,
  ): \Generator {
    if ($pageSize < 1) {
      throw new \InvalidArgumentException('pageSize must be >= 1.');
    }
    // Pagination by offset is unstable without an ordering. Default to the
    // primary id column when callers do not supply one.
    if ($order === []) {
      $order = ['id' => 'ASC'];
    }

    $offset = 0;
    do {
      $query = $this->connection()->select($table, 't')->fields('t');
      foreach ($conditions as $field => $value) {
        if (is_array($value)) {
          $query->condition($field, $value, 'IN');
        }
        else {
          $query->condition($field, $value);
        }
      }
      foreach ($order as $field => $direction) {
        $query->orderBy($field, $direction);
      }
      $query->range($offset, $pageSize);

      $rows = $query->execute()->fetchAll(FetchAs::Associative);
      if ($rows === []) {
        return;
      }
      foreach ($rows as $row) {
        yield $row;
      }
      $offset += count($rows);
    } while (count($rows) === $pageSize);
  }

}
