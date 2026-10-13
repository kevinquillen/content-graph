<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Import;

use Drupal\content_graph\Import\ImportApplierInterface;
use Drupal\content_graph\Import\ImportLogInterface;
use Drupal\content_graph\Import\PlanItemStatus;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Core\Entity\EntityInterface;

/**
 * End-to-end tests for ImportApplier: export, wipe, apply, verify.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class ImportApplierTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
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
   * The import log records this site's hash, not the package's.
   *
   * Conflict detection asks "has the target been edited since we last
   * imported it", and answers it by comparing the logged hash against the
   * target's current projection hash. Both sides therefore have to be
   * computed here. Logging the packaged hash compared a source-computed
   * value against a target-computed one, which agree only while every
   * site derives identical hashes for identical content.
   *
   * They do not. This test uses a divergence the module creates on
   * purpose: EntityApplier strips `user.roles`, because role assignment is
   * authorisation rather than content. So a packaged user carrying a role
   * lands without it, and the target's recomputed hash cannot match the
   * package's. Under the old behaviour that difference was written into
   * the log, and the next import of the same user reported a conflict and
   * blocked the whole package — with nobody having edited anything.
   */
  public function testImportLogRecordsThisSitesHashNotThePackagedOne(): void {
    Role::create(['id' => 'editor', 'label' => 'Editor'])->save();
    $author = User::create([
      'name' => 'hash author',
      'mail' => 'hash@example.test',
      'status' => 1,
      'roles' => ['editor'],
    ]);
    $author->save();
    $node = Node::create(['type' => 'article', 'title' => 'hash node', 'uid' => $author->id(), 'status' => 1]);
    $node->save();

    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);
    [$path, , $authorUuid] = $this->exportAndCaptureUuids($node, $author);

    try {
      $packagedHash = $this->projectionHash('user', $authorUuid);
      $this->assertNotNull($packagedHash, 'Precondition: the source indexed the author.');

      // Wipe so the apply recreates, which is where the role is stripped.
      $node->delete();
      $author->delete();

      $report = $this->container->get(ImportApplierInterface::class)->apply($path);
      $this->assertTrue($report->completed, $report->abortReason ?? 'apply should complete');

      $localHash = $this->projectionHash('user', $authorUuid);
      $logged = $this->container->get(ImportLogInterface::class)
        ->getLastImportedHash('user', $authorUuid);

      $this->assertNotNull($localHash);
      $this->assertSame(
        $localHash,
        $logged,
        'The log has to hold what this site now computes, or conflict detection compares incommensurable values.',
      );
      $this->assertNotSame(
        $packagedHash,
        $logged,
        'Sanity: this case really does diverge, so the assertion above is not vacuous.',
      );

      // The user-visible consequence: importing again must not claim the
      // target was edited.
      $second = $this->container->get(ImportApplierInterface::class)->apply($path);
      $this->assertTrue($second->completed, $second->abortReason ?? 'second apply should complete');
      foreach ($second->items as $item) {
        $this->assertNotSame(
          PlanItemStatus::Conflict,
          $item->status,
          sprintf('%s:%s must not conflict on re-import.', $item->entityType, $item->uuid),
        );
      }
    } finally {
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  /**
   * Helper: this site's projection hash for an entity, or NULL.
   */
  private function projectionHash(string $entityType, string $uuid): ?string {
    $rows = $this->container->get('content_graph.database')
      ->rows('content_graph_entity', ['entity_type' => $entityType, 'uuid' => $uuid]);
    $row = reset($rows);
    return $row === FALSE ? NULL : (string) $row['content_hash'];
  }

  /**
   * A create does not carry the packaged revision ID onto the target.
   *
   * Revision IDs are a global auto-increment per entity type, not a counter
   * per entity, and they advance on every save of every entity — so two
   * environments diverge on them much faster than on entity IDs. A target
   * with more editing churn is routinely ahead, and inserting at the
   * packaged revision ID then collides with an unrelated entity's revision
   * and fatals on the primary key.
   *
   * Reproduced here by occupying the packaged vid with a different node
   * before applying, which is exactly the live failure: a node packaged
   * with vid 34641 against a target already past it, where that vid
   * belonged to another node.
   */
  public function testCreateDoesNotReuseThePackagedRevisionId(): void {
    $author = User::create(['name' => 'vid author', 'status' => 1]);
    $author->save();
    $node = Node::create(['type' => 'article', 'title' => 'vid node', 'uid' => $author->id(), 'status' => 1]);
    $node->save();

    $nodeUuid = (string) $node->uuid();
    $packagedVid = (int) $node->getRevisionId();

    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);
    [$path] = $this->exportAndCaptureUuids($node, $author);

    try {
      $node->delete();

      // Occupy the packaged revision ID with an unrelated node, which is
      // what a busier target looks like.
      $squatter = Node::create(['type' => 'article', 'title' => 'squatter', 'uid' => $author->id()]);
      $squatter->save();

      while ((int) $squatter->getRevisionId() < $packagedVid) {
        $squatter->setNewRevision(TRUE);
        $squatter->save();
      }

      $this->assertGreaterThanOrEqual(
        $packagedVid,
        (int) $squatter->getRevisionId(),
        'Precondition: the packaged revision ID is no longer free.',
      );

      $report = $this->container->get(ImportApplierInterface::class)->apply($path);

      $this->assertTrue(
        $report->completed,
        sprintf('Apply must not collide on the revision ID. Abort: %s', $report->abortReason ?? '(none)'),
      );

      $applied = $this->loadByUuid('node', $nodeUuid);
      $this->assertNotNull($applied, 'The node has to land.');
      $this->assertNotSame(
        $packagedVid,
        (int) $applied->getRevisionId(),
        'The target allocates its own revision ID rather than reusing the packaged one.',
      );
    } finally {
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  /**
   * The same holds for an entity type whose revision key is not `vid`.
   *
   * Only node and media call it `vid`; block_content, taxonomy_term,
   * menu_link_content, path_alias and the rest use `revision_id`. A fix
   * that named `vid` would have repaired nodes and left every other
   * revisionable type colliding, so this covers the other branch.
   */
  public function testCreateDoesNotReuseRevisionIdForNonNodeTypes(): void {
    $revisionKey = $this->container->get('entity_type.manager')
      ->getDefinition('taxonomy_term')
      ->getKey('revision');

    $this->assertSame(
      'revision_id',
      $revisionKey,
      'Precondition: this type names its revision key differently from node.',
    );

    $author = User::create(['name' => 'term author', 'status' => 1]);
    $author->save();
    $term = Term::create(['vid' => 'tags', 'name' => 'revisioned tag']);
    $term->save();
    $node = Node::create([
      'type' => 'article',
      'title' => 'term host',
      'uid' => $author->id(),
      'status' => 1,
      'field_tags' => ['target_id' => $term->id()],
    ]);
    $node->save();

    $termUuid = (string) $term->uuid();
    $packagedRevisionId = (int) $term->getRevisionId();

    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);
    [$path] = $this->exportAndCaptureUuids($node, $author, $term);

    try {
      $node->delete();
      $term->delete();

      // Consume the packaged revision ID with an unrelated term.
      $squatter = Term::create(['vid' => 'tags', 'name' => 'squatter tag']);
      $squatter->save();

      while ((int) $squatter->getRevisionId() < $packagedRevisionId) {
        $squatter->setNewRevision(TRUE);
        $squatter->save();
      }

      $report = $this->container->get(ImportApplierInterface::class)->apply($path);

      $this->assertTrue(
        $report->completed,
        sprintf('Apply must not collide on the revision ID. Abort: %s', $report->abortReason ?? '(none)'),
      );

      $applied = $this->loadByUuid('taxonomy_term', $termUuid);
      $this->assertNotNull($applied, 'The term has to land.');
      $this->assertNotSame(
        $packagedRevisionId,
        (int) $applied->getRevisionId(),
        'The target allocates its own revision ID for this type too.',
      );
    } finally {
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  /**
   * Reverting on the source adds a revision on the target, not a rollback.
   *
   * Reverting in Drupal does not remove revisions; it writes a new one
   * carrying an older revision's values. So what the packager sees is
   * simply the current state, and the target applies it the way it applies
   * any other change — by cutting a revision of its own.
   *
   * The target's revision history is therefore its own record of what was
   * imported and when, not a mirror of the source's. Nothing tries to make
   * the two sets of revision IDs correspond, and they cannot: they are
   * independent auto-increments.
   */
  public function testRevertOnSourceCutsNewTargetRevision(): void {
    $author = User::create(['name' => 'revert author', 'status' => 1]);
    $author->save();
    $node = Node::create(['type' => 'article', 'title' => 'first title', 'uid' => $author->id(), 'status' => 1]);
    $node->save();

    $uuid = (string) $node->uuid();
    $firstRevisionId = (int) $node->getRevisionId();
    $storage = $this->container->get('entity_type.manager')->getStorage('node');

    // Edit, then revert — which writes a third revision holding the first
    // one's values rather than removing anything.
    $node->setTitle('second title')->setNewRevision(TRUE);
    $node->save();

    $original = $storage->loadRevision($firstRevisionId);
    $original->setNewRevision(TRUE);
    $original->isDefaultRevision(TRUE);
    $original->save();

    $reverted = $storage->loadUnchanged($node->id());
    $this->assertSame('first title', $reverted->label());
    $this->assertCount(3, $this->revisionIdsOf($uuid), 'Reverting adds a revision rather than removing any.');

    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($reverted);
    [$path] = $this->exportAndCaptureUuids($reverted, $author);

    try {
      // One site stands in for two, so the "target" has to be moved off the
      // packaged state — otherwise the apply is correctly a no-op and the
      // test proves nothing.
      $diverged = $storage->loadUnchanged($node->id());
      $diverged->setTitle('target went its own way')->setNewRevision(TRUE);
      $diverged->save();

      $before = $this->revisionIdsOf($uuid);
      $report = $this->container->get(ImportApplierInterface::class)->apply($path);

      $this->assertTrue($report->completed, $report->abortReason ?? 'apply should complete');

      $after = $this->revisionIdsOf($uuid);
      $this->assertGreaterThan(
        count($before),
        count($after),
        'Applying a reverted source cuts a new revision rather than deleting any.',
      );
      $this->assertSame(
        $before,
        array_slice($after, 0, count($before)),
        'And every revision the target already had survives untouched.',
      );
      $this->assertSame(
        'first title',
        $storage->loadUnchanged($node->id())->label(),
        'The target ends up holding the reverted content.',
      );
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
   * Applying a divergent package against an existing entity cuts a revision.
   *
   * The applier should preserve the existing revision history and add a
   * new revision carrying the packaged field values, with that new
   * revision becoming the default.
   */
  public function testApplyAgainstDivergentTargetCutsNewRevision(): void {
    $author = User::create(['name' => 'rev author', 'status' => 1]);
    $author->save();
    $node = Node::create([
      'type' => 'article',
      'title' => 'packaged title',
      'uid' => $author->id(),
      'status' => 1,
    ]);
    $node->save();
    $nodeUuid = (string) $node->uuid();

    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);
    [$path] = $this->exportAndCaptureUuids($node, $author);

    try {
      // Simulate the target diverging from the package after export by
      // mutating the local entity and re-indexing. The planner will see
      // package_hash != target_hash and plan CreateRevision.
      $node->setTitle('locally diverged title');
      $node->save();
      $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);

      $beforeRevisions = $this->revisionIdsOf($nodeUuid);
      $beforeCount = count($beforeRevisions);
      $this->assertGreaterThan(0, $beforeCount, 'Setup expects at least one prior revision.');

      $report = $this->container->get(ImportApplierInterface::class)->apply($path);
      $this->assertTrue($report->completed, sprintf('Apply must complete. Abort: %s', $report->abortReason ?? '(none)'));

      $counts = $report->countsBySuccess();
      $this->assertSame(1, $counts['revised'], 'Divergent node must be revised exactly once.');
      $this->assertSame(0, $counts['failed']);

      $afterRevisions = $this->revisionIdsOf($nodeUuid);
      $this->assertCount($beforeCount + 1, $afterRevisions, 'Exactly one new revision must be added on apply.');

      $reloaded = $this->loadByUuid('node', $nodeUuid);
      $this->assertSame('packaged title', (string) $reloaded->getTitle());
      $this->assertSame(max($afterRevisions), (int) $reloaded->getRevisionId(), 'New revision must be the default.');

      foreach ($beforeRevisions as $rid) {
        $previous = $this->container->get('entity_type.manager')
          ->getStorage('node')
          ->loadRevision($rid);
        $this->assertNotNull($previous, sprintf('Old revision %d must remain loadable after apply.', $rid));
      }
    } finally {
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  /**
   * Returns all revision ids for a node identified by UUID, oldest first.
   */
  private function revisionIdsOf(string $nodeUuid): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->allRevisions()
      ->condition('uuid', $nodeUuid)
      ->sort('vid', 'ASC')
      ->execute();
    return array_map('intval', array_keys($ids));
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

  /**
   * Asserts an entity of the given type and UUID exists on the target.
   */
  private function assertEntityExistsByUuid(string $entityType, string $uuid): void {
    $matches = $this->container->get('entity_type.manager')->getStorage($entityType)->loadByProperties(['uuid' => $uuid]);
    $this->assertNotEmpty($matches, sprintf('Expected %s with uuid %s to exist on target.', $entityType, $uuid));
  }

  /**
   * Loads an entity of the given type by its UUID.
   */
  private function loadByUuid(string $entityType, string $uuid): ?EntityInterface {
    $matches = $this->container->get('entity_type.manager')->getStorage($entityType)->loadByProperties(['uuid' => $uuid]);

    return reset($matches) ?: NULL;
  }

}
