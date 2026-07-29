<?php

declare(strict_types=1);

namespace Drupal\content_graph\Query;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;

/**
 * Fluent builder for recursive Common Table Expression queries.
 *
 * Use case: closure / ancestor / descendant queries over the
 * content_graph projection (and any other relational graph). The
 * SQL standard supports recursive Common Table Expressions
 * identically across MySQL 8+, MariaDB 10.2.2+, PostgreSQL, and
 * SQLite 3.8.3+ — Drupal's full supported database set.
 *
 * Why this wrapper instead of Drupal's built-in query builder:
 * Drupal's Select / Update / Insert / Delete classes have no
 * Common Table Expression primitive at all. `Select::expression()`
 * adds an SQL expression as a select column (`COUNT(*)`,
 * `MAX(field)`), not a `WITH ... AS (...)` clause. The only path
 * in core today is `$connection->query("WITH RECURSIVE ...")` with
 * hand-managed placeholders. This wrapper adds structure: typed
 * builder methods, deterministic SQL assembly, bind-variable
 * collision detection, multi-Common Table Expression support, and
 * a single seam for tests to pin the generated SQL.
 *
 * @code
 * $query = new CommonTableExpressionQuery();
 * $query
 *   ->commonTableExpression('descendants')
 *   ->columns('uuid', 'entity_type', 'depth')
 *   ->anchor(
 *       'SELECT uuid, entity_type, 0 FROM content_graph_entity WHERE uuid = :root',
 *       [':root' => $rootUuid],
 *   )
 *   ->recursive(
 *       "SELECT e.uuid, e.entity_type, d.depth + 1
 *        FROM content_graph_edge edge
 *        INNER JOIN content_graph_entity e ON edge.target_uuid = e.uuid
 *        INNER JOIN descendants d ON edge.source_uuid = d.uuid
 *        WHERE d.depth < :max_depth",
 *       [':max_depth' => 10],
 *   );
 * $query->select('SELECT * FROM descendants ORDER BY depth, uuid');
 *
 * $sql = $query->toSql();                  // → assembled SQL string
 * $bindings = $query->getBindings();       // → merged bind variables
 * $rows = $query->execute($connection);    // → list of associative rows
 * @endcode
 */
final class CommonTableExpressionQuery {

  /**
   * Named Common Table Expressions in registration order.
   *
   * Order is preserved in the assembled WITH clause so operators
   * can rely on later expressions referring to earlier ones.
   *
   * @var array<string, CommonTableExpressionDefinition>
   */
  private array $expressions = [];

  /**
   * The final SELECT clause that consumes the Common Table Expressions.
   */
  private ?string $selectSql = NULL;

  /**
   * Bind variables used by the SELECT clause.
   *
   * @var array<string, mixed>
   */
  private array $selectBindings = [];

  /**
   * Registers (or returns) a Common Table Expression with the given name.
   *
   * Calling twice with the same name returns the same definition,
   * so the builder is happy with both
   *   $q->commonTableExpression('foo')->anchor(...);
   *   $q->commonTableExpression('foo')->recursive(...);
   * and chained calls on the same expression.
   */
  public function commonTableExpression(string $name): CommonTableExpressionDefinition {
    if (!isset($this->expressions[$name])) {
      $this->expressions[$name] = new CommonTableExpressionDefinition($name);
    }
    return $this->expressions[$name];
  }

  /**
   * Sets the final SELECT clause that consumes the Common Table Expressions.
   *
   * The clause is appended after the WITH block exactly as given. Required:
   * a Common Table Expression query without a SELECT is meaningless.
   */
  public function select(string $sql, array $bindings = []): self {
    $sql = trim($sql);
    if ($sql === '') {
      throw new CommonTableExpressionQueryException(
        'SELECT clause must not be empty.',
      );
    }
    foreach (array_keys($bindings) as $key) {
      if (!is_string($key) || $key === '' || $key[0] !== ':') {
        throw new CommonTableExpressionQueryException(sprintf(
          'Bind variable keys in the SELECT must be non-empty strings starting with ":". Got "%s".',
          (string) $key,
        ));
      }
    }
    $this->selectSql = $sql;
    $this->selectBindings = $bindings;
    return $this;
  }

  /**
   * Assembles the full SQL string the query would execute.
   *
   * Format:
   *
   *   WITH RECURSIVE
   *   name1 (col1, col2) AS (
   *     anchor_sql
   *     UNION ALL
   *     recursive_sql
   *   ),
   *   name2 AS (
   *     anchor_sql
   *   )
   *   SELECT * FROM name1
   *
   * `RECURSIVE` is included iff at least one Common Table Expression
   * has a recursive part. Without `RECURSIVE`, PostgreSQL would
   * reject the query even when it parses on MySQL — so we always
   * include the keyword when any expression needs it, which keeps
   * the output portable.
   */
  public function toSql(): string {
    if ($this->expressions === []) {
      throw new CommonTableExpressionQueryException(
        'CommonTableExpressionQuery requires at least one Common Table Expression before toSql() can be called.',
      );
    }
    if ($this->selectSql === NULL) {
      throw new CommonTableExpressionQueryException(
        'CommonTableExpressionQuery requires a select() clause before toSql() can be called.',
      );
    }
    $anyRecursive = FALSE;
    $bodies = [];
    foreach ($this->expressions as $expression) {
      if ($expression->isRecursive()) {
        $anyRecursive = TRUE;
      }
      $bodies[] = $expression->render();
    }
    $with = $anyRecursive ? 'WITH RECURSIVE' : 'WITH';
    return sprintf(
      "%s\n%s\n%s",
      $with,
      implode(",\n", $bodies),
      $this->selectSql,
    );
  }

  /**
   * Returns the bind variables for the full query.
   *
   * Merges each Common Table Expression's bindings with the SELECT clause's
   * bindings. Throws on collision so the same placeholder name can't
   * ambiguously mean two different values. Operators rename their
   * placeholders.
   *
   * @return array<string, mixed>
   *   Bind variables keyed by placeholder name.
   */
  public function getBindings(): array {
    $merged = [];
    foreach ($this->expressions as $expression) {
      foreach ($expression->bindings() as $key => $value) {
        if (array_key_exists($key, $merged) && $merged[$key] !== $value) {
          throw new CommonTableExpressionQueryException(sprintf(
            'Bind variable "%s" is used with conflicting values across Common Table Expressions or the SELECT. Rename one to disambiguate.',
            $key,
          ));
        }
        $merged[$key] = $value;
      }
    }
    foreach ($this->selectBindings as $key => $value) {
      if (array_key_exists($key, $merged) && $merged[$key] !== $value) {
        throw new CommonTableExpressionQueryException(sprintf(
          'Bind variable "%s" is used with conflicting values across Common Table Expressions or the SELECT. Rename one to disambiguate.',
          $key,
        ));
      }
      $merged[$key] = $value;
    }
    return $merged;
  }

  /**
   * Executes the assembled query and returns the rows as associative arrays.
   *
   * @return list<array<string, mixed>>
   *   The result rows, each keyed by column name.
   */
  public function execute(Connection $connection): array {
    $sql = $this->toSql();
    $bindings = $this->getBindings();
    $statement = $connection->query($sql, $bindings);
    return $statement->fetchAll(FetchAs::Associative) ?: [];
  }

  /**
   * Returns the registered Common Table Expressions.
   *
   * Intended for tests and introspection.
   *
   * @return array<string, CommonTableExpressionDefinition>
   *   Common Table Expression definitions keyed by name.
   */
  public function getExpressions(): array {
    return $this->expressions;
  }

}
