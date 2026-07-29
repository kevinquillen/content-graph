<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Unit\Query;

use Drupal\content_graph\Query\CommonTableExpressionDefinition;
use Drupal\content_graph\Query\CommonTableExpressionQuery;
use Drupal\content_graph\Query\CommonTableExpressionQueryException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the recursive Common Table Expression query builder.
 *
 * Asserts SQL construction (exact string output, deterministic
 * formatting) and validation (rejects bad identifiers, empty SQL,
 * missing anchors, bind-variable collisions). The builder is a pure
 * function over its inputs so these tests don't touch a database.
 */
#[Group('content_graph')]
final class CommonTableExpressionQueryTest extends TestCase {

  /**
   * Rejects an expression name that is not a valid identifier.
   */
  public function testInvalidExpressionNameThrows(): void {
    $query = new CommonTableExpressionQuery();
    $this->expectException(CommonTableExpressionQueryException::class);
    $this->expectExceptionMessage('must match');
    $query->commonTableExpression('1bad name');
  }

  /**
   * Rejects a column name that is not a valid identifier.
   */
  public function testInvalidColumnNameThrows(): void {
    $query = new CommonTableExpressionQuery();
    $this->expectException(CommonTableExpressionQueryException::class);
    $query->commonTableExpression('descendants')->columns('uuid', 'bad column');
  }

  /**
   * Accepts identifiers containing underscores and digits.
   */
  public function testValidIdentifiersPass(): void {
    $query = new CommonTableExpressionQuery();
    $expression = $query
      ->commonTableExpression('descendants_with_underscores')
      ->columns('uuid', 'parent_id', 'depth_1');
    $this->assertSame('descendants_with_underscores', $expression->name());
  }

  /**
   * Rejects anchor SQL that is empty or whitespace only.
   */
  public function testEmptyAnchorThrows(): void {
    $query = new CommonTableExpressionQuery();
    $this->expectException(CommonTableExpressionQueryException::class);
    $this->expectExceptionMessage('anchor SQL must not be empty');
    $query->commonTableExpression('foo')->anchor("   \n  ");
  }

  /**
   * Rejects recursive SQL that is empty.
   */
  public function testEmptyRecursiveThrows(): void {
    $query = new CommonTableExpressionQuery();
    $this->expectException(CommonTableExpressionQueryException::class);
    $query->commonTableExpression('foo')->recursive('');
  }

  /**
   * Rejects a select clause that is empty.
   */
  public function testEmptySelectThrows(): void {
    $query = new CommonTableExpressionQuery();
    $this->expectException(CommonTableExpressionQueryException::class);
    $query->select('');
  }

  /**
   * Rejects anchor bindings whose keys lack a colon prefix.
   */
  public function testAnchorBindingWithoutColonPrefixThrows(): void {
    $query = new CommonTableExpressionQuery();
    $this->expectException(CommonTableExpressionQueryException::class);
    $this->expectExceptionMessage('must be non-empty strings starting with ":"');
    $query->commonTableExpression('foo')->anchor(
      'SELECT 1',
      ['no_colon' => 'value'],
    );
  }

  /**
   * Rejects recursive bindings that use an empty key.
   */
  public function testRecursiveBindingWithEmptyKeyThrows(): void {
    $query = new CommonTableExpressionQuery();
    $this->expectException(CommonTableExpressionQueryException::class);
    $query->commonTableExpression('foo')->recursive(
      'SELECT 1',
      ['' => 'value'],
    );
  }

  /**
   * Rejects select bindings whose keys lack a colon prefix.
   */
  public function testSelectBindingWithoutColonPrefixThrows(): void {
    $query = new CommonTableExpressionQuery();
    $this->expectException(CommonTableExpressionQueryException::class);
    $query->select('SELECT * FROM foo WHERE id = :id', ['id' => 1]);
  }

  /**
   * Fails to render when no expression has been registered.
   */
  public function testToSqlThrowsWithoutExpressions(): void {
    $query = new CommonTableExpressionQuery();
    $query->select('SELECT 1');
    $this->expectException(CommonTableExpressionQueryException::class);
    $this->expectExceptionMessage('requires at least one Common Table Expression');
    $query->toSql();
  }

  /**
   * Fails to render when no select clause has been set.
   */
  public function testToSqlThrowsWithoutSelect(): void {
    $query = new CommonTableExpressionQuery();
    $query->commonTableExpression('foo')->anchor('SELECT 1');
    $this->expectException(CommonTableExpressionQueryException::class);
    $this->expectExceptionMessage('requires a select() clause');
    $query->toSql();
  }

  /**
   * Fails to render when an expression has no anchor.
   */
  public function testRenderingExpressionWithoutAnchorThrows(): void {
    $query = new CommonTableExpressionQuery();
    $query->commonTableExpression('foo');
    $query->select('SELECT * FROM foo');
    $this->expectException(CommonTableExpressionQueryException::class);
    $this->expectExceptionMessage('has no anchor');
    $query->toSql();
  }

  /**
   * Emits WITH without RECURSIVE for a non-recursive expression.
   */
  public function testNonRecursiveExpressionEmitsWithKeywordNotRecursive(): void {
    $query = new CommonTableExpressionQuery();
    $query
      ->commonTableExpression('orphans')
      ->columns('uuid', 'label')
      ->anchor("SELECT uuid, label\nFROM content_graph_entity\nWHERE deleted = 0");
    $query->select("SELECT *\nFROM orphans");

    $expected = <<<'SQL'
WITH
orphans (uuid, label) AS (
  SELECT uuid, label
  FROM content_graph_entity
  WHERE deleted = 0
)
SELECT *
FROM orphans
SQL;
    $this->assertSame($expected, $query->toSql());
  }

  /**
   * Renders a single recursive expression to the expected SQL.
   */
  public function testSingleRecursiveExpressionRendersCorrectly(): void {
    $query = new CommonTableExpressionQuery();
    $query
      ->commonTableExpression('descendants')
      ->columns('uuid', 'depth')
      ->anchor(
        "SELECT uuid, 0 AS depth\nFROM content_graph_entity\nWHERE uuid = :root",
        [':root' => 'abc-uuid'],
      )
      ->recursive(
        "SELECT e.uuid, d.depth + 1\nFROM content_graph_edge edge\nJOIN content_graph_entity e ON edge.target_uuid = e.uuid\nJOIN descendants d ON edge.source_uuid = d.uuid\nWHERE d.depth < :max_depth",
        [':max_depth' => 10],
      );
    $query->select("SELECT *\nFROM descendants\nORDER BY depth, uuid");

    $expected = <<<'SQL'
WITH RECURSIVE
descendants (uuid, depth) AS (
  SELECT uuid, 0 AS depth
  FROM content_graph_entity
  WHERE uuid = :root
  UNION ALL
  SELECT e.uuid, d.depth + 1
  FROM content_graph_edge edge
  JOIN content_graph_entity e ON edge.target_uuid = e.uuid
  JOIN descendants d ON edge.source_uuid = d.uuid
  WHERE d.depth < :max_depth
)
SELECT *
FROM descendants
ORDER BY depth, uuid
SQL;
    $this->assertSame($expected, $query->toSql());
  }

  /**
   * Omits the column list when no columns are declared.
   */
  public function testColumnsAreOptional(): void {
    $query = new CommonTableExpressionQuery();
    $query
      ->commonTableExpression('foo')
      ->anchor('SELECT 1');
    $query->select('SELECT * FROM foo');

    $sql = $query->toSql();
    $this->assertStringContainsString('foo AS (', $sql);
    $this->assertStringNotContainsString('foo (', $sql);
  }

  /**
   * Defaults recursive members to a UNION ALL connector.
   */
  public function testRecursiveDefaultsToUnionAll(): void {
    $query = new CommonTableExpressionQuery();
    $query
      ->commonTableExpression('foo')
      ->anchor('SELECT 1 AS n')
      ->recursive('SELECT n + 1 FROM foo WHERE n < 5');
    $query->select('SELECT * FROM foo');
    $this->assertStringContainsString("UNION ALL\n  SELECT n + 1", $query->toSql());
    $this->assertStringNotContainsString("\n  UNION\n", $query->toSql());
  }

  /**
   * Switches the connector to a distinct UNION via union().
   */
  public function testUnionCanBeSwitchedToDistinct(): void {
    $query = new CommonTableExpressionQuery();
    $query
      ->commonTableExpression('foo')
      ->anchor('SELECT 1 AS n')
      ->recursive('SELECT n + 1 FROM foo WHERE n < 5')
      ->union();
    $query->select('SELECT * FROM foo');
    $this->assertStringContainsString("UNION\n  SELECT", $query->toSql());
    $this->assertStringNotContainsString('UNION ALL', $query->toSql());
  }

  /**
   * Reverts a prior union() call back to UNION ALL.
   */
  public function testUnionAllUndoesUnion(): void {
    $query = new CommonTableExpressionQuery();
    $query
      ->commonTableExpression('foo')
      ->anchor('SELECT 1 AS n')
      ->recursive('SELECT n + 1 FROM foo WHERE n < 5')
      ->union()
      ->unionAll();
    $query->select('SELECT * FROM foo');
    $this->assertStringContainsString('UNION ALL', $query->toSql());
  }

  /**
   * Renders multiple expressions comma-separated in registration order.
   */
  public function testMultipleExpressionsAreCommaSeparatedInOrder(): void {
    $query = new CommonTableExpressionQuery();
    $query
      ->commonTableExpression('ancestors')
      ->anchor('SELECT 1 AS uuid')
      ->recursive('SELECT 2 FROM ancestors');
    $query
      ->commonTableExpression('descendants')
      ->anchor('SELECT 3 AS uuid')
      ->recursive('SELECT 4 FROM descendants');
    $query->select('SELECT * FROM ancestors UNION SELECT * FROM descendants');

    $sql = $query->toSql();
    // Ancestors registered first must appear first.
    $this->assertLessThan(
      strpos($sql, 'descendants AS'),
      strpos($sql, 'ancestors AS'),
    );
    // The expressions are comma-separated, terminated by the SELECT.
    $this->assertStringContainsString(
      "),\ndescendants AS (",
      $sql,
    );
  }

  /**
   * Emits WITH RECURSIVE when any expression is recursive.
   */
  public function testWithRecursiveTriggeredIfAnyExpressionIsRecursive(): void {
    $query = new CommonTableExpressionQuery();
    $query->commonTableExpression('a')->anchor('SELECT 1');
    $query->commonTableExpression('b')->anchor('SELECT 2')->recursive('SELECT 3 FROM b');
    $query->select('SELECT * FROM a');
    $this->assertStringStartsWith('WITH RECURSIVE', $query->toSql());
  }

  /**
   * Omits the RECURSIVE keyword when no expression is recursive.
   */
  public function testNoneRecursiveDoesNotEmitRecursiveKeyword(): void {
    $query = new CommonTableExpressionQuery();
    $query->commonTableExpression('a')->anchor('SELECT 1');
    $query->commonTableExpression('b')->anchor('SELECT 2');
    $query->select('SELECT * FROM a');
    $sql = $query->toSql();
    $this->assertStringStartsWith('WITH', $sql);
    $this->assertStringNotContainsString('RECURSIVE', $sql);
  }

  /**
   * Returns the same definition when a name is reused.
   */
  public function testCommonTableExpressionByNameReturnsSameDefinition(): void {
    $query = new CommonTableExpressionQuery();
    $a = $query->commonTableExpression('foo')->anchor('SELECT 1');
    $b = $query->commonTableExpression('foo')->recursive('SELECT 2 FROM foo');
    $this->assertSame($a, $b, 'Repeated commonTableExpression() calls hit the same builder.');

    $query->select('SELECT * FROM foo');
    $sql = $query->toSql();
    $this->assertStringContainsString('SELECT 1', $sql);
    $this->assertStringContainsString('SELECT 2 FROM foo', $sql);
  }

  /**
   * Merges bindings across expressions and the select clause.
   */
  public function testBindingsAreMergedAcrossExpressionsAndSelect(): void {
    $query = new CommonTableExpressionQuery();
    $query
      ->commonTableExpression('ancestors')
      ->anchor('SELECT :root_uuid AS uuid', [':root_uuid' => 'abc'])
      ->recursive('SELECT :max_depth FROM ancestors', [':max_depth' => 10]);
    $query->select('SELECT * FROM ancestors WHERE id > :min_id', [':min_id' => 0]);

    $this->assertSame(
      [
        ':root_uuid' => 'abc',
        ':max_depth' => 10,
        ':min_id' => 0,
      ],
      $query->getBindings(),
    );
  }

  /**
   * Treats identical colliding bindings as idempotent.
   */
  public function testCollidingBindingsWithSameValueAreIdempotent(): void {
    $query = new CommonTableExpressionQuery();
    $query
      ->commonTableExpression('a')
      ->anchor('SELECT :shared', [':shared' => 'same']);
    $query
      ->commonTableExpression('b')
      ->anchor('SELECT :shared', [':shared' => 'same']);
    $query->select('SELECT * FROM a');

    // Same key + same value across multiple expressions is fine —
    // operator clearly meant the same thing.
    $this->assertSame([':shared' => 'same'], $query->getBindings());
  }

  /**
   * Rejects colliding bindings that carry different values.
   */
  public function testCollidingBindingsWithDifferentValuesThrow(): void {
    $query = new CommonTableExpressionQuery();
    $query
      ->commonTableExpression('a')
      ->anchor('SELECT :shared', [':shared' => 'foo']);
    $query
      ->commonTableExpression('b')
      ->anchor('SELECT :shared', [':shared' => 'bar']);
    $query->select('SELECT * FROM a');

    $this->expectException(CommonTableExpressionQueryException::class);
    $this->expectExceptionMessage('Rename one to disambiguate');
    $query->getBindings();
  }

  /**
   * Rejects select bindings that conflict with expression bindings.
   */
  public function testSelectBindingsConflictWithExpressionBindings(): void {
    $query = new CommonTableExpressionQuery();
    $query
      ->commonTableExpression('a')
      ->anchor('SELECT :limit', [':limit' => 5]);
    $query->select('SELECT * FROM a LIMIT :limit', [':limit' => 10]);

    $this->expectException(CommonTableExpressionQueryException::class);
    $query->getBindings();
  }

  /**
   * Returns the registered definitions from getExpressions().
   */
  public function testGetExpressionsReturnsRegisteredDefinitions(): void {
    $query = new CommonTableExpressionQuery();
    $query->commonTableExpression('alpha')->anchor('SELECT 1');
    $query->commonTableExpression('beta')->anchor('SELECT 2');

    $expressions = $query->getExpressions();
    $this->assertSame(['alpha', 'beta'], array_keys($expressions));
    $this->assertContainsOnlyInstancesOf(
      CommonTableExpressionDefinition::class,
      $expressions,
    );
  }

  /**
   * Pins the assembled SQL and bindings for the canonical descendants walk.
   */
  public function testCanonicalDescendantsWalkSqlIsStable(): void {
    $query = new CommonTableExpressionQuery();
    $query
      ->commonTableExpression('descendants')
      ->columns('uuid', 'entity_type', 'depth')
      ->anchor(
        "SELECT uuid, entity_type, 0\nFROM content_graph_entity\nWHERE entity_type = :root_type AND uuid = :root_uuid",
        [':root_type' => 'node', ':root_uuid' => 'abc'],
      )
      ->recursive(
        "SELECT e.uuid, e.entity_type, d.depth + 1\nFROM content_graph_edge edge\nINNER JOIN content_graph_entity e\n  ON edge.target_entity_type = e.entity_type AND edge.target_uuid = e.uuid\nINNER JOIN descendants d\n  ON edge.source_entity_type = 'node' AND edge.source_uuid = d.uuid\nWHERE d.depth < :max_depth",
        [':max_depth' => 5],
      );
    $query->select(
      "SELECT DISTINCT entity_type, uuid, depth\nFROM descendants\nORDER BY depth, entity_type, uuid",
    );

    $expected = <<<'SQL'
WITH RECURSIVE
descendants (uuid, entity_type, depth) AS (
  SELECT uuid, entity_type, 0
  FROM content_graph_entity
  WHERE entity_type = :root_type AND uuid = :root_uuid
  UNION ALL
  SELECT e.uuid, e.entity_type, d.depth + 1
  FROM content_graph_edge edge
  INNER JOIN content_graph_entity e
    ON edge.target_entity_type = e.entity_type AND edge.target_uuid = e.uuid
  INNER JOIN descendants d
    ON edge.source_entity_type = 'node' AND edge.source_uuid = d.uuid
  WHERE d.depth < :max_depth
)
SELECT DISTINCT entity_type, uuid, depth
FROM descendants
ORDER BY depth, entity_type, uuid
SQL;
    $this->assertSame($expected, $query->toSql());

    $this->assertSame(
      [
        ':root_type' => 'node',
        ':root_uuid' => 'abc',
        ':max_depth' => 5,
      ],
      $query->getBindings(),
    );
  }

}
