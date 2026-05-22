<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Import;

use Drupal\content_graph\Import\ImportApplierInterface;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;

/**
 * End-to-end tests for ImportApplier: export, wipe, apply, verify.
 */
#[Group('content_graph')]
final class ImportApplierTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'content_graph_taxonomy',
    'content_graph_user',
    'field',
    'filter',
    'node',
    'system',
    'taxonomy',
    'text',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
      'content_graph_import_log',
    ]);
    $this->installConfig(['field', 'filter', 'node', 'system']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    FieldStorageConfig::create([
      'entity_type' => 'node',
      'field_name' => 'field_tags',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'taxonomy_term'],
    ])->save();
    FieldConfig::create([
      'entity_type' => 'node',
      'bundle' => 'article',
      'field_name' => 'field_tags',
      'label' => 'Tags',
    ])->save();
  }

  /**
   * Build a package, wipe the target, apply, verify entities are recreated.
   */
  public function testApplyRecreatesEntitiesAfterWipe(): void {
    $author = User::create(['name' => 'apply author', 'mail' => 'apply@example.test', 'status' => 1]);
    $author->save();
    $term = Term::create(['vid' => 'tags', 'name' => 'apply tag']);
    $term->save();
    $node = Node::create([
      'type' => 'article',
      'title' => 'apply node',
      'uid' => $author->id(),
      'status' => 1,
      'field_tags' => ['target_id' => $term->id()],
    ]);
    $node->save();

    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);
    [$path, $nodeUuid, $authorUuid, $termUuid] = $this->exportAndCaptureUuids($node, $author, $term);

    try {
      // Wipe the target so the applier has to recreate everything.
      $node->delete();
      $term->delete();
      $author->delete();

      $report = $this->container->get(ImportApplierInterface::class)->apply($path);

      $this->assertTrue($report->started, 'Apply should have started.');
      $this->assertTrue($report->completed, sprintf('Apply should complete cleanly. Abort: %s', $report->abortReason ?? '(none)'));

      $counts = $report->countsBySuccess();
      $this->assertGreaterThanOrEqual(3, $counts['created'], 'At minimum node, user, term must be created.');
      $this->assertSame(0, $counts['failed']);

      // Entities exist with their packaged UUIDs.
      $this->assertEntityExistsByUuid('node', $nodeUuid);
      $this->assertEntityExistsByUuid('user', $authorUuid);
      $this->assertEntityExistsByUuid('taxonomy_term', $termUuid);

      // The node's tag reference resolves to the recreated term.
      $reloadedNode = $this->loadByUuid('node', $nodeUuid);
      $reloadedTerm = $this->loadByUuid('taxonomy_term', $termUuid);
      $this->assertSame((int) $reloadedTerm->id(), (int) $reloadedNode->get('field_tags')->target_id);
    } finally {
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  /**
   * Re-applying the same package is a no-op (all skip_identical).
   */
  public function testReapplyingSamePackageIsNoOp(): void {
    $author = User::create(['name' => 'reapply author', 'status' => 1]);
    $author->save();
    $node = Node::create(['type' => 'article', 'title' => 'reapply node', 'uid' => $author->id(), 'status' => 1]);
    $node->save();
    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);
    [$path] = $this->exportAndCaptureUuids($node, $author);

    try {
      // First apply records every entity in the log.
      $report1 = $this->container->get(ImportApplierInterface::class)->apply($path);
      $this->assertTrue($report1->completed);

      // Second apply must see everything as skip_identical.
      $report2 = $this->container->get(ImportApplierInterface::class)->apply($path);
      $this->assertTrue($report2->completed, sprintf('Second apply must complete. Abort: %s', $report2->abortReason ?? '(none)'));
      $counts2 = $report2->countsBySuccess();
      $this->assertSame(0, $counts2['created'] + $counts2['revised'] + $counts2['failed']);
      $this->assertGreaterThan(0, $counts2['skipped']);
    } finally {
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  /**
   * Exports a package and returns [path, ...uuids in arg order].
   */
  private function exportAndCaptureUuids(Node $node, User $author, ?Term $term = NULL): array {
    $output = tempnam(sys_get_temp_dir(), 'cg-apply-') . '.zip';
    if (file_exists($output)) {
      unlink($output);
    }
    $this->container->get(ContentPackageBuilderInterface::class)->build(
      roots: [['entity_type' => 'node', 'uuid' => $node->uuid()]],
      outputPath: $output,
    );
    $uuids = [$output, (string) $node->uuid(), (string) $author->uuid()];
    if ($term !== NULL) {
      $uuids[] = (string) $term->uuid();
    }
    return $uuids;
  }

  private function assertEntityExistsByUuid(string $entityType, string $uuid): void {
    $matches = $this->container->get('entity_type.manager')->getStorage($entityType)->loadByProperties(['uuid' => $uuid]);
    $this->assertNotEmpty($matches, sprintf('Expected %s with uuid %s to exist on target.', $entityType, $uuid));
  }

  private function loadByUuid(string $entityType, string $uuid) {
    $matches = $this->container->get('entity_type.manager')->getStorage($entityType)->loadByProperties(['uuid' => $uuid]);
    return reset($matches);
  }

}
