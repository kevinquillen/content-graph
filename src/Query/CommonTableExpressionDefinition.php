<?php

declare(strict_types=1);

namespace Drupal\content_graph\Query;

/**
 * One named Common Table Expression inside a RecursiveCommonTableExpressionQuery.
 *
 * Holds a name, optional column list, an anchor (base case) SQL
 * fragment, an optional recursive SQL fragment, and the bind
 * variables each fragment uses. The parent
 * RecursiveCommonTableExpressionQuery orchestrates serialization and
 * bind-variable merging across all Common Table Expressions in the
 * query.
 *
 * Use via the parent's fluent API:
 *
 * @code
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
 * @endcode
 */
final class CommonTableExpressionDefinition {

  /**
   * Identifier pattern used for Common Table Expression names and
   * column names.
   *
   * Strict SQL identifier shape: starts with a letter or underscore,
   * followed by letters/digits/underscores. Quoted identifiers
   * (backticks, double quotes) are intentionally NOT supported here
   * — keeping identifiers unquoted means the assembled SQL stays
   * portable across MySQL/PostgreSQL/SQLite without further escaping.
   */
  public const IDENTIFIER_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';

  /**
   * @var list<string>
   */
  private array $columns = [];

  private ?string $anchorSql = NULL;

  /**
   * @var array<string, mixed>
   */
  private array $anchorBindings = [];

  private ?string $recursiveSql = NULL;

  /**
   * @var array<string, mixed>
   */
  private array $recursiveBindings = [];

  /**
   * 'UNION ALL' (default) or 'UNION'. Drives the connector between
   * the anchor and recursive subqueries.
   */
  private string $unionMode = 'UNION ALL';

  public function __construct(private readonly string $name) {
    if (preg_match(self::IDENTIFIER_PATTERN, $name) !== 1) {
      throw new RecursiveCommonTableExpressionQueryException(sprintf(
        'Common Table Expression name "%s" must match %s.',
        $name,
        self::IDENTIFIER_PATTERN,
      ));
    }
  }

  /**
   * Returns this Common Table Expression's name (used by the parent
   * for identifier collision detection and SQL assembly).
   */
  public function name(): string {
    return $this->name;
  }

  /**
   * Declares the column names this Common Table Expression exposes.
   *
   * Optional — many Common Table Expressions work fine without
   * explicit columns. Useful when the recursive part's column types
   * should be inferred from the anchor's expression types, or when
   * you want to rename columns for readability.
   */
  public function columns(string ...$columns): self {
    foreach ($columns as $column) {
      if (preg_match(self::IDENTIFIER_PATTERN, $column) !== 1) {
        throw new RecursiveCommonTableExpressionQueryException(sprintf(
          'Common Table Expression column "%s" must match %s.',
          $column,
          self::IDENTIFIER_PATTERN,
        ));
      }
    }
    $this->columns = array_values($columns);
    return $this;
  }

  /**
   * Sets the anchor (base case) SQL and its bind variables.
   *
   * Required — a Common Table Expression without an anchor is
   * meaningless. Throws on empty SQL or invalid bind-variable keys.
   */
  public function anchor(string $sql, array $bindings = []): self {
    $sql = trim($sql);
    if ($sql === '') {
      throw new RecursiveCommonTableExpressionQueryException(sprintf(
        'Common Table Expression "%s" anchor SQL must not be empty.',
        $this->name,
      ));
    }
    self::validateBindingKeys(
      $bindings,
      sprintf('anchor of Common Table Expression "%s"', $this->name),
    );
    $this->anchorSql = $sql;
    $this->anchorBindings = $bindings;
    return $this;
  }

  /**
   * Sets the recursive SQL and its bind variables.
   *
   * Defaults to UNION ALL between anchor and recursive parts; call
   * ->union() to switch to UNION (deduplicated rows).
   */
  public function recursive(string $sql, array $bindings = []): self {
    $sql = trim($sql);
    if ($sql === '') {
      throw new RecursiveCommonTableExpressionQueryException(sprintf(
        'Common Table Expression "%s" recursive SQL must not be empty.',
        $this->name,
      ));
    }
    self::validateBindingKeys(
      $bindings,
      sprintf('recursive of Common Table Expression "%s"', $this->name),
    );
    $this->recursiveSql = $sql;
    $this->recursiveBindings = $bindings;
    return $this;
  }

  /**
   * Switches the anchor↔recursive connector to UNION (dedupes rows).
   * Default is UNION ALL.
   */
  public function union(): self {
    $this->unionMode = 'UNION';
    return $this;
  }

  /**
   * Switches the connector back to UNION ALL. Useful for un-doing
   * a ->union() call.
   */
  public function unionAll(): self {
    $this->unionMode = 'UNION ALL';
    return $this;
  }

  /**
   * TRUE when this Common Table Expression has a recursive part.
   * Drives the parent's decision to emit `WITH RECURSIVE` vs `WITH`.
   */
  public function isRecursive(): bool {
    return $this->recursiveSql !== NULL;
  }

  /**
   * Returns the assembled bindings (anchor + recursive merged) so
   * the parent query can include them in the final bind set.
   *
   * @return array<string, mixed>
   */
  public function bindings(): array {
    return $this->anchorBindings + $this->recursiveBindings;
  }

  /**
   * Renders this Common Table Expression as one body of the parent's
   * WITH clause:
   *
   *   name (col1, col2) AS (
   *     anchor_sql
   *     UNION ALL
   *     recursive_sql
   *   )
   *
   * Indentation is deterministic so tests can pin against it.
   */
  public function render(): string {
    if ($this->anchorSql === NULL) {
      throw new RecursiveCommonTableExpressionQueryException(sprintf(
        'Common Table Expression "%s" has no anchor.',
        $this->name,
      ));
    }
    $columns = $this->columns === []
      ? ''
      : ' (' . implode(', ', $this->columns) . ')';
    $body = $this->anchorSql;
    if ($this->recursiveSql !== NULL) {
      // Plain concatenation — the global 2-space indent below
      // applies to UNION/UNION ALL too, so no extra prefix needed.
      $body .= "\n" . $this->unionMode . "\n" . $this->recursiveSql;
    }
    // Indent the body by two spaces relative to the AS ( wrapper so
    // multi-line anchor/recursive fragments read cleanly.
    $indented = preg_replace('/^/m', '  ', $body) ?? $body;
    return sprintf("%s%s AS (\n%s\n)", $this->name, $columns, $indented);
  }

  /**
   * Validates that every binding key is a non-empty string starting
   * with `:`. PDO accepts unprefixed keys but Drupal's connection
   * normalizes to colon-prefixed; we require the prefix consistently
   * to avoid surprising rewrites.
   *
   * @param array<string, mixed> $bindings
   */
  private static function validateBindingKeys(array $bindings, string $where): void {
    foreach (array_keys($bindings) as $key) {
      if (!is_string($key) || $key === '' || $key[0] !== ':') {
        throw new RecursiveCommonTableExpressionQueryException(sprintf(
          'Bind variable keys in %s must be non-empty strings starting with ":". Got "%s".',
          $where,
          (string) $key,
        ));
      }
    }
  }

}
