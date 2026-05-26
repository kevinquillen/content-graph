<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Unit\Query;

use Drupal\content_graph\Query\CommonTableExpressionDefinition;
use Drupal\content_graph\Query\RecursiveCommonTableExpressionQuery;
use Drupal\content_graph\Query\RecursiveCommonTableExpressionQueryException;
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
final class RecursiveCommonTableExpressionQueryTest extends TestCase {

  /* ----------------------------------------------------------------
   *  Identifier validation
   * ---------------------------------------------------------------- */

  public function testInvalidExpressionNameThrows(): void {
    $query = new RecursiveCommonTableExpressionQuery();
    $this->expectException(RecursiveCommonTableExpressionQueryException::class);
    $this->expectExceptionMessage('must match');
    $query->commonTableExpression('1bad name');
  }

  public function testInvalidColumnNameThrows(): void {
    $query = new RecursiveCommonTableExpressionQuery();
    $this->expectException(RecursiveCommonTableExpressionQueryException::class);
    $query->commonTableExpression('descendants')->columns('uuid', 'bad column');
  }

  public function testValidIdentifiersPass(): void {
    $query = new RecursiveCommonTableExpressionQuery();
    $expression = $query
      ->commonTableExpression('descendants_with_underscores')
      ->columns('uuid', 'parent_id', 'depth_1');
    $this->assertSame('descendants_with_underscores', $expression->name());
  }

  /* ----------------------------------------------------------------
   *  Anchor + recursive SQL validation
   * ---------------------------------------------------------------- */

  public function testEmptyAnchorThrows(): void {
    $query = new RecursiveCommonTableExpressionQuery();
    $this->expectException(RecursiveCommonTableExpressionQueryException::class);
    $this->expectExceptionMessage('anchor SQL must not be empty');
    $query->commonTableExpression('foo')->anchor("   \n  ");
  }

  public function testEmptyRecursiveThrows(): void {
    $query = new RecursiveCommonTableExpressionQuery();
    $this->expectException(RecursiveCommonTableExpressionQueryException::class);
    $query->commonTableExpression('foo')->recursive('');
  }

  public function testEmptySelectThrows(): void {
    $query = new RecursiveCommonTableExpressionQuery();
    $this->expectException(RecursiveCommonTableExpressionQueryException::class);
    $query->select('');
  }

  /* ----------------------------------------------------------------
   *  Bind variable validation
   * ---------------------------------------------------------------- */

  public function testAnchorBindingWithoutColonPrefixThrows(): void {
    $query = new RecursiveCommonTableExpressionQuery();
    $this->expectException(RecursiveCommonTableExpressionQueryException::class);
    $this->expectExceptionMessage('must be non-empty strings starting with ":"');
    $query->commonTableExpression('foo')->anchor(
      'SELECT 1',
      ['no_colon' => 'value'],
    );
  }

  public function testRecursiveBindingWithEmptyKeyThrows(): void {
    $query = new RecursiveCommonTableExpressionQuery();
    $this->expectException(RecursiveCommonTableExpressionQueryException::class);
    $query->commonTableExpression('foo')->recursive(
      'SELECT 1',
      ['' => 'value'],
    );
  }

  public function testSelectBindingWithoutColonPrefixThrows(): void {
    $query = new RecursiveCommonTableExpressionQuery();
    $this->expectException(RecursiveCommonTableExpressionQueryException::class);
    $query->select('SELECT * FROM foo WHERE id = :id', ['id' => 1]);
  }

  /* ----------------------------------------------------------------
   *  toSql() lifecycle errors
   * ---------------------------------------------------------------- */

  public function testToSqlThrowsWithoutExpressions(): void {
    $query = new RecursiveCommonTableExpressionQuery();
    $query->select('SELECT 1');
    $this->expectException(RecursiveCommonTableExpressionQueryException::class);
    $this->expectExceptionMessage('requires at least one Common Table Expression');
    $query->toSql();
  }

  public function testToSqlThrowsWithoutSelect(): void {
    $query = new RecursiveCommonTableExpressionQuery();
    $query->commonTableExpression('foo')->anchor('SELECT 1');
    $this->expectException(RecursiveCommonTableExpressionQueryException::class);
    $this->expectExceptionMessage('requires a select() clause');
    $query->toSql();
  }

  public function testRenderingExpressionWithoutAnchorThrows(): void {
    $query = new RecursiveCommonTableExpressionQuery();
    $query->commonTableExpression('foo');
    $query->select('SELECT * FROM foo');
    $this->expectException(RecursiveCommonTableExpressionQueryException::class);
    $this->expectExceptionMessage('has no anchor');
    $query->toSql();
  }

  /* ----------------------------------------------------------------
   *  SQL output — non-recursive Common Table Expression
   * ---------------------------------------------------------------- */

  public function testNonRecursiveExpressionEmitsWithKeywordNotRecursive(): void {
    $query = new RecursiveCommonTableExpressionQuery();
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

  /* ----------------------------------------------------------------
   *  SQL output — single recursive expression
   * ---------------------------------------------------------------- */

  public function testSingleRecursiveExpressionRendersCorrectly(): void {
    $query = new RecursiveCommonTableExpressionQuery();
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

  public function testColumnsAreOptional(): void {
    $query = new RecursiveCommonTableExpressionQuery();
    $query
      ->commonTableExpression('foo')
      ->anchor('SELECT 1');
    $query->select('SELECT * FROM foo');

    $sql = $query->toSql();
    $this->assertStringContainsString('foo AS (', $sql);
    $this->assertStringNotContainsString('foo (', $sql);
  }

  /* ----------------------------------------------------------------
   *  SQL output — UNION vs UNION ALL connector
   * ---------------------------------------------------------------- */

  public function testRecursiveDefaultsToUnionAll(): void {
    $query = new RecursiveCommonTableExpressionQuery();
    $query
      ->commonTableExpression('foo')
      ->anchor('SELECT 1 AS n')
      ->recursive('SELECT n + 1 FROM foo WHERE n < 5');
    $query->select('SELECT * FROM foo');
    $this->assertStringContainsString("UNION ALL\n  SELECT n + 1", $query->toSql());
    $this->assertStringNotContainsString("\n  UNION\n", $query->toSql());
  }

  public function testUnionCanBeSwitchedToDistinct(): void {
    $query = new RecursiveCommonTableExpressionQuery();
    $query
      ->commonTableExpression('foo')
      ->anchor('SELECT 1 AS n')
      ->recursive('SELECT n + 1 FROM foo WHERE n < 5')
      ->union();
    $query->select('SELECT * FROM foo');
    $this->assertStringContainsString("UNION\n  SELECT", $query->toSql());
    $this->assertStringNotContainsString('UNION ALL', $query->toSql());
  }

  public function testUnionAllUndoesUnion(): void {
    $query = new RecursiveCommonTableExpressionQuery();
    $query
      ->commonTableExpression('foo')
      ->anchor('SELECT 1 AS n')
      ->recursive('SELECT n + 1 FROM foo WHERE n < 5')
      ->union()
      ->unionAll();
    $query->select('SELECT * FROM foo');
    $this->assertStringContainsString('UNION ALL', $query->toSql());
  }

  /* ----------------------------------------------------------------
   *  SQL output — multiple Common Table Expressions
   * ---------------------------------------------------------------- */

  public function testMultipleExpressionsAreCommaSeparatedInOrder(): void {
    $query = new RecursiveCommonTableExpressionQuery();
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
    // ancestors registered first must appear first.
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

  public function testWithRecursiveTriggeredIfAnyExpressionIsRecursive(): void {
    $query = new RecursiveCommonTableExpressionQuery();
    $query->commonTableExpression('a')->anchor('SELECT 1');
    $query->commonTableExpression('b')->anchor('SELECT 2')->recursive('SELECT 3 FROM b');
    $query->select('SELECT * FROM a');
    $this->assertStringStartsWith('WITH RECURSIVE', $query->toSql());
  }

  public function testNoneRecursiveDoesNotEmitRecursiveKeyword(): void {
    $query = new RecursiveCommonTableExpressionQuery();
    $query->commonTableExpression('a')->anchor('SELECT 1');
    $query->commonTableExpression('b')->anchor('SELECT 2');
    $query->select('SELECT * FROM a');
    $sql = $query->toSql();
    $this->assertStringStartsWith('WITH', $sql);
    $this->assertStringNotContainsString('RECURSIVE', $sql);
  }

  /* ----------------------------------------------------------------
   *  Repeat-name semantics
   * ---------------------------------------------------------------- */

  public function testCommonTableExpressionByNameReturnsSameDefinition(): void {
    $query = new RecursiveCommonTableExpressionQuery();
    $a = $query->commonTableExpression('foo')->anchor('SELECT 1');
    $b = $query->commonTableExpression('foo')->recursive('SELECT 2 FROM foo');
    $this->assertSame($a, $b, 'Repeated commonTableExpression() calls hit the same builder.');

    $query->select('SELECT * FROM foo');
    $sql = $query->toSql();
    $this->assertStringContainsString('SELECT 1', $sql);
    $this->assertStringContainsString('SELECT 2 FROM foo', $sql);
  }

  /* ----------------------------------------------------------------
   *  getBindings — merging + collision detection
   * ---------------------------------------------------------------- */

  public function testBindingsAreMergedAcrossExpressionsAndSelect(): void {
    $query = new RecursiveCommonTableExpressionQuery();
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

  public function testCollidingBindingsWithSameValueAreIdempotent(): void {
    $query = new RecursiveCommonTableExpressionQuery();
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

  public function testCollidingBindingsWithDifferentValuesThrow(): void {
    $query = new RecursiveCommonTableExpressionQuery();
    $query
      ->commonTableExpression('a')
      ->anchor('SELECT :shared', [':shared' => 'foo']);
    $query
      ->commonTableExpression('b')
      ->anchor('SELECT :shared', [':shared' => 'bar']);
    $query->select('SELECT * FROM a');

    $this->expectException(RecursiveCommonTableExpressionQueryException::class);
    $this->expectExceptionMessage('Rename one to disambiguate');
    $query->getBindings();
  }

  public function testSelectBindingsConflictWithExpressionBindings(): void {
    $query = new RecursiveCommonTableExpressionQuery();
    $query
      ->commonTableExpression('a')
      ->anchor('SELECT :limit', [':limit' => 5]);
    $query->select('SELECT * FROM a LIMIT :limit', [':limit' => 10]);

    $this->expectException(RecursiveCommonTableExpressionQueryException::class);
    $query->getBindings();
  }

  /* ----------------------------------------------------------------
   *  Introspection
   * ---------------------------------------------------------------- */

  public function testGetExpressionsReturnsRegisteredDefinitions(): void {
    $query = new RecursiveCommonTableExpressionQuery();
    $query->commonTableExpression('alpha')->anchor('SELECT 1');
    $query->commonTableExpression('beta')->anchor('SELECT 2');

    $expressions = $query->getExpressions();
    $this->assertSame(['alpha', 'beta'], array_keys($expressions));
    $this->assertContainsOnlyInstancesOf(
      CommonTableExpressionDefinition::class,
      $expressions,
    );
  }

  /* ----------------------------------------------------------------
   *  Real-world example — content_graph closure walk
   *
   *  Locks the full assembled SQL for the canonical recursive walk
   *  use case (descendants of a root, capped at max_depth). This is
   *  the query the existing GraphTraversal would express natively
   *  via this wrapper; pinning it here documents the expected output
   *  for downstream readers.
   * ---------------------------------------------------------------- */

  public function testCanonicalDescendantsWalkSqlIsStable(): void {
    $query = new RecursiveCommonTableExpressionQuery();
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
