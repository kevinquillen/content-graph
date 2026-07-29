<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Import;

use Drupal\content_graph\Import\EntityApplierInterface;
use Drupal\content_graph\Import\ImportPlanItem;
use Drupal\content_graph\Import\PlanItemStatus;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests EntityApplier create / create_revision / skip_identical paths.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class EntityApplierTest extends KernelTestBase {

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
   * The entity applier under test.
   */
  private EntityApplierInterface $applier;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['field', 'filter', 'node', 'system']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    $this->applier = $this->container->get(EntityApplierInterface::class);
  }

  /**
   * Create produces a new entity with the packaged UUID preserved.
   */
  public function testCreateProducesNewEntityWithPackagedUuid(): void {
    $uuid = '11111111-1111-4111-8111-111111111111';
    $payload = [
      'entity_type' => 'node',
      'uuid' => $uuid,
      'bundle' => 'article',
      'langcode' => 'en',
      'fields' => [
        'title' => ['type' => 'string', 'values' => [['value' => 'created from import']]],
      ],
    ];
    $item = new ImportPlanItem('node', $uuid, 'article', PlanItemStatus::Create);

    $result = $this->applier->apply($item, $payload, NULL);

    $this->assertTrue($result->success, $result->errorMessage ?? '');
    $matches = $this->container->get('entity_type.manager')->getStorage('node')->loadByProperties(['uuid' => $uuid]);
    $this->assertCount(1, $matches);
    $node = reset($matches);
    $this->assertSame('created from import', (string) $node->label());
  }

  /**
   * CreateRevision updates the existing entity and cuts a new revision.
   */
  public function testCreateRevisionUpdatesExistingEntity(): void {
    $author = User::create(['name' => 'rev author', 'status' => 1]);
    $author->save();
    $node = Node::create(['type' => 'article', 'title' => 'original', 'uid' => $author->id(), 'status' => 1]);
    $node->save();
    $originalRevisionId = $node->getRevisionId();

    $payload = [
      'entity_type' => 'node',
      'uuid' => (string) $node->uuid(),
      'bundle' => 'article',
      'fields' => [
        'title' => ['type' => 'string', 'values' => [['value' => 'updated by import']]],
      ],
    ];
    $item = new ImportPlanItem('node', (string) $node->uuid(), 'article', PlanItemStatus::CreateRevision);

    $result = $this->applier->apply($item, $payload, $node);

    $this->assertTrue($result->success, $result->errorMessage ?? '');
    $reloaded = Node::load($node->id());
    $this->assertSame('updated by import', (string) $reloaded->label());
    $this->assertNotSame($originalRevisionId, $reloaded->getRevisionId(), 'A new revision must be cut.');
  }

  /**
   * Updates a non-revisionable entity in place for CreateRevision plans.
   *
   * CreateRevision on a non-revisionable entity type (User) must update
   * in place without calling setNewRevision(). Before this guard,
   * ContentEntityBase satisfied the instanceof RevisionableInterface
   * check even when the entity type itself didn't support revisions, so
   * setNewRevision() threw a LogicException ("Entity type user does not
   * support revisions.") mid-apply, aborting the run and rolling back
   * every prior successful entity in the package.
   */
  public function testCreateRevisionUpdatesNonRevisionableEntityInPlace(): void {
    $existing = User::create([
      'name' => 'before-import',
      'mail' => 'before@example.test',
      'status' => 1,
    ]);
    $existing->save();
    $originalUid = $existing->id();

    $payload = [
      'entity_type' => 'user',
      'uuid' => (string) $existing->uuid(),
      'user_stub' => TRUE,
      'fields' => [
        'name' => ['type' => 'string', 'values' => [['value' => 'after-import']]],
      ],
    ];
    $item = new ImportPlanItem(
      'user',
      (string) $existing->uuid(),
      NULL,
      PlanItemStatus::CreateRevision,
    );

    $result = $this->applier->apply($item, $payload, $existing);

    $this->assertTrue(
      $result->success,
      'Non-revisionable update must succeed: ' . ($result->errorMessage ?? ''),
    );
    $reloaded = User::load($originalUid);
    $this->assertSame('after-import', (string) $reloaded->getAccountName());
  }

  /**
   * Reference fields rewrite packaged target_uuid to local target_id.
   */
  public function testReferenceFieldsResolveTargetUuidToLocalId(): void {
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

    $term = Term::create(['vid' => 'tags', 'name' => 'pre-existing term']);
    $term->save();

    $nodeUuid = '22222222-2222-4222-8222-222222222222';
    $payload = [
      'entity_type' => 'node',
      'uuid' => $nodeUuid,
      'bundle' => 'article',
      'fields' => [
        'title' => ['type' => 'string', 'values' => [['value' => 'tagged']]],
        'field_tags' => [
          'type' => 'entity_reference',
          'values' => [
            ['target_entity_type' => 'taxonomy_term', 'target_uuid' => (string) $term->uuid()],
          ],
        ],
      ],
    ];
    $result = $this->applier->apply(
      new ImportPlanItem('node', $nodeUuid, 'article', PlanItemStatus::Create),
      $payload,
      NULL,
    );

    $this->assertTrue($result->success, $result->errorMessage ?? '');
    $matches = $this->container->get('entity_type.manager')->getStorage('node')->loadByProperties(['uuid' => $nodeUuid]);
    $node = reset($matches);
    $this->assertSame((int) $term->id(), (int) $node->get('field_tags')->target_id);
    $this->assertEmpty($result->warnings, 'Resolved reference should produce no warning.');
  }

  /**
   * Unresolvable references are dropped with a warning rather than crashing.
   */
  public function testUnresolvableReferencesAreDroppedWithWarning(): void {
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

    $nodeUuid = '33333333-3333-4333-8333-333333333333';
    $payload = [
      'entity_type' => 'node',
      'uuid' => $nodeUuid,
      'bundle' => 'article',
      'fields' => [
        'title' => ['type' => 'string', 'values' => [['value' => 'tagged']]],
        'field_tags' => [
          'type' => 'entity_reference',
          'values' => [
            ['target_entity_type' => 'taxonomy_term', 'target_uuid' => 'does-not-exist-on-target'],
          ],
        ],
      ],
    ];
    $result = $this->applier->apply(
      new ImportPlanItem('node', $nodeUuid, 'article', PlanItemStatus::Create),
      $payload,
      NULL,
    );

    $this->assertTrue($result->success, $result->errorMessage ?? '');
    $this->assertNotEmpty($result->warnings);
    $this->assertStringContainsString('could not be resolved', $result->warnings[0]);
    $matches = $this->container->get('entity_type.manager')->getStorage('node')->loadByProperties(['uuid' => $nodeUuid]);
    $node = reset($matches);
    $this->assertNull($node->get('field_tags')->target_id);
  }

  /**
   * User_stub flag forces status=0 on the new user.
   */
  public function testUserStubLandsBlocked(): void {
    $uuid = '44444444-4444-4444-8444-444444444444';
    $payload = [
      'entity_type' => 'user',
      'uuid' => $uuid,
      'bundle' => 'user',
      'user_stub' => TRUE,
      'fields' => [
        'name' => ['type' => 'string', 'values' => [['value' => 'imported stub']]],
        'mail' => ['type' => 'email', 'values' => [['value' => 'stub@example.test']]],
      ],
    ];
    $result = $this->applier->apply(
      new ImportPlanItem('user', $uuid, 'user', PlanItemStatus::Create),
      $payload,
      NULL,
    );

    $this->assertTrue($result->success, $result->errorMessage ?? '');
    $matches = $this->container->get('entity_type.manager')->getStorage('user')->loadByProperties(['uuid' => $uuid]);
    $user = reset($matches);
    $this->assertSame('0', (string) $user->get('status')->value, 'Stub users must land blocked.');
  }

  /**
   * Incoming User payloads cannot grant roles — security boundary.
   *
   * Content promotion is for content, not authorization. The applier
   * strips the `roles` field from every User payload regardless of
   * what the package carries. Newly-created users land with just
   * `authenticated` (plus the user_stub blocked status). Existing
   * users keep whatever roles the target admin granted them; the
   * push never overwrites.
   *
   * If this test fails, a content push has a privilege escalation
   * vector and the apply path needs review.
   */
  public function testIncomingRolesAreStrippedFromUserPayloads(): void {
    $uuid = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
    $payload = [
      'entity_type' => 'user',
      'uuid' => $uuid,
      'bundle' => 'user',
      'fields' => [
        'name' => ['type' => 'string', 'values' => [['value' => 'incoming user']]],
        'mail' => ['type' => 'email', 'values' => [['value' => 'incoming@example.test']]],
        'status' => ['type' => 'boolean', 'values' => [['value' => 1]]],
        // The package claims the user should be administrator. The
        // applier MUST discard this at the boundary.
        'roles' => [
          'type' => 'entity_reference',
          'values' => [
            ['target_entity_type' => 'user_role', 'target_uuid' => 'administrator'],
          ],
        ],
      ],
    ];
    $item = new ImportPlanItem('user', $uuid, 'user', PlanItemStatus::Create);
    $result = $this->applier->apply($item, $payload, NULL);

    $this->assertTrue($result->success);
    $matches = $this->container->get('entity_type.manager')->getStorage('user')->loadByProperties(['uuid' => $uuid]);
    $created = reset($matches);
    $this->assertNotEmpty($created, 'User created.');
    $this->assertNotContains(
      'administrator',
      $created->getRoles(),
      'A content push must not grant the administrator role even when the package claims it.',
    );
    $this->assertNotEmpty(
      array_filter($result->warnings, static fn (string $w): bool => str_contains($w, 'Field "roles"')),
      'The applier surfaces a warning when stripping security-boundary fields so operators see what happened.',
    );
  }

  /**
   * Returns success when applyCreate hits a UUID another worker created.
   *
   * Two workers both plan as `create` based on a snapshot where the
   * uuid didn't exist. Worker A wins the insert; worker B's save throws
   * IntegrityConstraintViolationException. The applier catches it,
   * re-loads via the matcher, and returns success pointing at the
   * winner's local id. Operator sees a race-detected warning in the
   * report rather than a confusing duplicate-key failure.
   */
  public function testApplyCreateDefendsAgainstUuidRace(): void {
    $contestedUuid = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $author = User::create(['name' => 'race author', 'status' => 1]);
    $author->save();
    // Simulate Worker A having won by pre-creating the contested entity.
    $winner = Node::create([
      'type' => 'article',
      'title' => 'winner content',
      'uid' => $author->id(),
      'status' => 1,
      'uuid' => $contestedUuid,
    ]);
    $winner->save();

    // Worker B's plan said "create" — call applyCreate for the same
    // uuid. Should NOT throw; should return success with the winner's
    // local id and a race-detected warning.
    $payload = [
      'entity_type' => 'node',
      'uuid' => $contestedUuid,
      'bundle' => 'article',
      'langcode' => 'en',
      'fields' => [
        'title' => ['type' => 'string', 'values' => [['value' => 'loser content']]],
      ],
    ];
    $item = new ImportPlanItem('node', $contestedUuid, 'article', PlanItemStatus::Create);

    $result = $this->applier->apply($item, $payload, NULL);

    $this->assertTrue($result->success, $result->errorMessage ?? '');
    $this->assertSame((string) $winner->id(), $result->entityId);
    $this->assertNotEmpty(
      array_filter($result->warnings, static fn (string $w): bool => str_contains($w, 'race detected')),
      'Race-detected warning must surface in the result so operators see what happened.',
    );
    // Verify the winner's content is intact — the loser's apply did
    // NOT overwrite.
    $reloaded = Node::load($winner->id());
    $this->assertSame('winner content', (string) $reloaded->label());
  }

  /**
   * SkipIdentical is a no-op that returns success.
   */
  public function testSkipIdenticalIsNoOp(): void {
    $author = User::create(['name' => 'skip author', 'status' => 1]);
    $author->save();
    $node = Node::create(['type' => 'article', 'title' => 'untouched', 'uid' => $author->id(), 'status' => 1]);
    $node->save();
    $originalRevisionId = $node->getRevisionId();

    $result = $this->applier->apply(
      new ImportPlanItem('node', (string) $node->uuid(), 'article', PlanItemStatus::SkipIdentical),
      ['entity_type' => 'node', 'uuid' => (string) $node->uuid()],
      $node,
    );

    $this->assertTrue($result->success);
    $reloaded = Node::load($node->id());
    $this->assertSame($originalRevisionId, $reloaded->getRevisionId(), 'SkipIdentical must not change the entity.');
  }

}
