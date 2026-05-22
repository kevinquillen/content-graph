<?php

declare(strict_types=1);

namespace Drupal\content_graph;

use Drupal\Core\Database\Connection;

/**
 * Defines the graph database gateway contract.
 */
interface GraphDatabaseInterface {

  /**
   * Returns the content graph database connection.
   *
   * @return \Drupal\Core\Database\Connection
   *   The configured content_graph connection, or the default connection when
   *   a sidecar connection is not defined.
   */
  public function connection(): Connection;

  /**
   * Truncates all content graph tables.
   */
  public function truncate(): void;

  /**
   * Upserts a row by key fields.
   *
   * @param string $table
   *   The graph table name.
   * @param array $keys
   *   The merge key fields.
   * @param array $fields
   *   The fields to insert or update.
   */
  public function upsert(string $table, array $keys, array $fields): void;

  /**
   * Loads rows from a graph table.
   *
   * @param string $table
   *   The graph table name.
   * @param array $conditions
   *   Field equality conditions keyed by column name.
   * @param array $order
   *   Sort directions keyed by column name.
   *
   * @return array
   *   Matching rows as associative arrays.
   */
  public function rows(string $table, array $conditions = [], array $order = []): array;

}
