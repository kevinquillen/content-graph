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
   *   Field equality conditions keyed by column name. Scalar values produce
   *   `=`, list values produce `IN(...)`.
   * @param array $order
   *   Sort directions keyed by column name.
   *
   * @return array
   *   Matching rows as associative arrays.
   */
  public function rows(string $table, array $conditions = [], array $order = []): array;

  /**
   * Iterates rows from a graph table in pages without materializing them all.
   *
   * Memory-bounded alternative to rows() for bulk-export-scale reads. The
   * iterator fetches one page at a time and yields each row, so callers can
   * stream millions of rows without piling the whole result into PHP memory.
   *
   * Ordering is required (and defaults to the primary `id` column when
   * omitted) because pagination by offset is unstable without it.
   *
   * @param string $table
   *   The graph table name.
   * @param array $conditions
   *   Field equality conditions keyed by column name. Same semantics as
   *   rows().
   * @param array $order
   *   Sort directions keyed by column name. Defaults to `['id' => 'ASC']`.
   * @param int $pageSize
   *   Rows fetched per database round trip. Larger pages reduce query count;
   *   smaller pages reduce peak memory.
   *
   * @return \Generator<int, array<string, mixed>>
   *   Yields one row per iteration as an associative array.
   */
  public function iterate(
    string $table,
    array $conditions = [],
    array $order = [],
    int $pageSize = 1000,
  ): \Generator;

}
