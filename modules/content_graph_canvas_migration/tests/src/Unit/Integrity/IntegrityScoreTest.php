<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_canvas_migration\Unit\Integrity;

use Drupal\content_graph_canvas_migration\Integrity\DropRecord;
use Drupal\content_graph_canvas_migration\Integrity\IntegrityScore;
use Drupal\content_graph_canvas_migration\Integrity\IntegrityStatus;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Drupal\content_graph_canvas_migration\Integrity\IntegrityScore
 * @covers \Drupal\content_graph_canvas_migration\Integrity\IntegrityStatus
 */
#[Group('content_graph_canvas_migration')]
final class IntegrityScoreTest extends TestCase {

  private const SOURCE_UUID = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
  private const TARGET_UUID = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

  public function testCleanFactoryReturnsCleanStatusAndPerfectScore(): void {
    $score = IntegrityScore::clean(self::SOURCE_UUID, self::TARGET_UUID);
    $this->assertSame(IntegrityStatus::CLEAN, $score->status);
    $this->assertSame(100, $score->score);
    $this->assertSame([], $score->drops);
    $this->assertNull($score->error);
    $this->assertTrue($score->status->isPassing());
  }

  public function testNotMigratedFactoryReturnsZeroScoreAndError(): void {
    $score = IntegrityScore::notMigrated(self::SOURCE_UUID);
    $this->assertSame(IntegrityStatus::NOT_MIGRATED, $score->status);
    $this->assertSame(0, $score->score);
    $this->assertNull($score->targetUuid);
    $this->assertSame('no_migration_run_for_source', $score->error);
    $this->assertFalse($score->status->isPassing());
  }

  public function testFailFactoryReturnsZeroScoreAndPropagatesError(): void {
    $score = IntegrityScore::fail(self::SOURCE_UUID, self::TARGET_UUID, 'tree_count_mismatch: expected 3 items, target has 2');
    $this->assertSame(IntegrityStatus::FAIL, $score->status);
    $this->assertSame(0, $score->score);
    $this->assertStringContainsString('tree_count_mismatch', $score->error ?? '');
    $this->assertFalse($score->status->isPassing());
  }

  public function testWithDropsEmptyArrayCollapsesToClean(): void {
    $score = IntegrityScore::withDrops(self::SOURCE_UUID, self::TARGET_UUID, []);
    $this->assertSame(IntegrityStatus::CLEAN, $score->status);
    $this->assertSame(100, $score->score);
  }

  public function testWithDropsUnacknowledgedPicksDropsPresent(): void {
    $score = IntegrityScore::withDrops(self::SOURCE_UUID, self::TARGET_UUID, [
      $this->drop('unmapped_instance:cpt_legacy'),
      $this->drop('dropped_field:cpt_hero:fld-1'),
    ]);
    $this->assertSame(IntegrityStatus::DROPS_PRESENT, $score->status);
    $this->assertSame(98, $score->score);
    $this->assertCount(2, $score->drops);
    $this->assertFalse($score->status->isPassing());
  }

  public function testWithDropsAllAcknowledgedPromotesToAcknowledged(): void {
    $score = IntegrityScore::withDrops(self::SOURCE_UUID, self::TARGET_UUID, [
      $this->drop('unmapped_instance:cpt_legacy', acknowledged: TRUE),
      $this->drop('dropped_field:cpt_hero:fld-1', acknowledged: TRUE),
    ]);
    $this->assertSame(IntegrityStatus::ACKNOWLEDGED, $score->status);
    $this->assertSame(98, $score->score);
    $this->assertTrue($score->status->isPassing());
  }

  public function testWithDropsPartiallyAcknowledgedStaysDropsPresent(): void {
    $score = IntegrityScore::withDrops(self::SOURCE_UUID, self::TARGET_UUID, [
      $this->drop('unmapped_instance:cpt_legacy', acknowledged: TRUE),
      $this->drop('dropped_field:cpt_hero:fld-1'),
    ]);
    $this->assertSame(IntegrityStatus::DROPS_PRESENT, $score->status);
  }

  public function testScoreNeverGoesBelowZeroEvenWithHugeDrops(): void {
    $manyDrops = [];
    for ($i = 0; $i < 150; $i++) {
      $manyDrops[] = $this->drop("dropped_field:c:$i");
    }
    $score = IntegrityScore::withDrops(self::SOURCE_UUID, self::TARGET_UUID, $manyDrops);
    $this->assertSame(0, $score->score);
  }

  public function testUnacknowledgedDropsFiltersOutAcknowledgedOnes(): void {
    $score = IntegrityScore::withDrops(self::SOURCE_UUID, self::TARGET_UUID, [
      $this->drop('a', acknowledged: TRUE),
      $this->drop('b'),
      $this->drop('c', acknowledged: TRUE),
      $this->drop('d'),
    ]);
    $unacknowledged = $score->unacknowledgedDrops();
    $this->assertCount(2, $unacknowledged);
    $this->assertSame('b', $unacknowledged[0]->signature);
    $this->assertSame('d', $unacknowledged[1]->signature);
  }

  private function drop(string $signature, bool $acknowledged = FALSE): DropRecord {
    return new DropRecord(
      kind: DropRecord::KIND_UNMAPPED_INSTANCE,
      identifier: 'test',
      reason: 'test',
      signature: $signature,
      acknowledged: $acknowledged,
    );
  }

}
