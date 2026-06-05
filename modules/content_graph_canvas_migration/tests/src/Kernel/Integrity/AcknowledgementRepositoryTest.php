<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_canvas_migration\Kernel\Integrity;

use Drupal\content_graph_canvas_migration\Integrity\AcknowledgementRepository;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * @covers \Drupal\content_graph_canvas_migration\Integrity\AcknowledgementRepository
 */
#[Group('content_graph_canvas_migration')]
final class AcknowledgementRepositoryTest extends KernelTestBase {

  /**
   * Module is NOT declared in $modules because its dependency chain
   * (cohesion, canvas, content_graph_site_studio, content_graph_canvas)
   * is too heavy to bootstrap for a focused repository test.
   * Instead, we install the schema directly from the .install file
   * and instantiate the repository with the kernel-provided
   * database connection.
   *
   * {@inheritdoc}
   */
  protected static $modules = [];

  private AcknowledgementRepository $repository;

  protected function setUp(): void {
    parent::setUp();
    require_once __DIR__ . '/../../../../content_graph_canvas_migration.install';
    $schema = content_graph_canvas_migration_schema();
    $this->container->get('database')->schema()
      ->createTable('canvas_migration_acknowledgement', $schema['canvas_migration_acknowledgement']);
    $this->repository = new AcknowledgementRepository(
      $this->container->get('database'),
      $this->container->get('datetime.time'),
    );
  }

  public function testAcknowledgeReturnsHydratedValueObject(): void {
    $ack = $this->repository->acknowledge('unmapped_instance:cpt_legacy', 1, 'no canvas equivalent');
    $this->assertSame('unmapped_instance:cpt_legacy', $ack->signature);
    $this->assertSame(1, $ack->acknowledgedByUid);
    $this->assertSame('no canvas equivalent', $ack->note);
    $this->assertGreaterThan(0, $ack->acknowledgedAt);
  }

  public function testIsAcknowledgedReflectsStorage(): void {
    $this->assertFalse($this->repository->isAcknowledged('dropped_field:cpt_hero:fld-1'));
    $this->repository->acknowledge('dropped_field:cpt_hero:fld-1', 1);
    $this->assertTrue($this->repository->isAcknowledged('dropped_field:cpt_hero:fld-1'));
  }

  public function testRevokeRemovesAcknowledgement(): void {
    $this->repository->acknowledge('test:sig', 1);
    $this->repository->revoke('test:sig');
    $this->assertFalse($this->repository->isAcknowledged('test:sig'));
  }

  public function testRevokeIsNoopForUnknownSignature(): void {
    $this->repository->revoke('test:never_existed');
    $this->assertFalse($this->repository->isAcknowledged('test:never_existed'));
  }

  /**
   * Upsert semantics: re-acknowledging refreshes the row rather
   * than creating a duplicate. The unique key on `signature`
   * enforces this at the schema level too.
   */
  public function testReAcknowledgeRefreshesNoteAndUid(): void {
    $this->repository->acknowledge('test:sig', 1, 'first note');
    $this->repository->acknowledge('test:sig', 2, 'updated note');
    $ack = $this->repository->get('test:sig');
    $this->assertNotNull($ack);
    $this->assertSame(2, $ack->acknowledgedByUid);
    $this->assertSame('updated note', $ack->note);
    $this->assertCount(1, $this->repository->all());
  }

  public function testGetReturnsNullForUnknown(): void {
    $this->assertNull($this->repository->get('test:never'));
  }

  public function testAcknowledgedSetFiltersInputToAckedOnly(): void {
    $this->repository->acknowledge('test:a', 1);
    $this->repository->acknowledge('test:c', 1);
    $set = $this->repository->acknowledgedSet(['test:a', 'test:b', 'test:c', 'test:d']);
    $this->assertSame(['test:a' => TRUE, 'test:c' => TRUE], $set);
  }

  public function testAcknowledgedSetEmptyInputReturnsEmpty(): void {
    $this->repository->acknowledge('test:sig', 1);
    $this->assertSame([], $this->repository->acknowledgedSet([]));
  }

  public function testAllReturnsMostRecentFirst(): void {
    // Insert with explicit timestamps so ordering is deterministic.
    $this->container->get('database')->insert('canvas_migration_acknowledgement')
      ->fields([
        'signature' => 't:older',
        'acknowledged_by_uid' => 1,
        'acknowledged_at' => 1000,
        'note' => NULL,
      ])
      ->execute();
    $this->container->get('database')->insert('canvas_migration_acknowledgement')
      ->fields([
        'signature' => 't:newer',
        'acknowledged_by_uid' => 1,
        'acknowledged_at' => 2000,
        'note' => NULL,
      ])
      ->execute();
    $all = $this->repository->all();
    $this->assertCount(2, $all);
    $this->assertSame('t:newer', $all[0]->signature);
    $this->assertSame('t:older', $all[1]->signature);
  }

  public function testAllReturnsEmptyArrayWhenNothingAcknowledged(): void {
    $this->assertSame([], $this->repository->all());
  }

}
