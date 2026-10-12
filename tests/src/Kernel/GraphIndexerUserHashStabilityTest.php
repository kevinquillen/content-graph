<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that user content_hash reflects only packageable identity fields.
 *
 * Volatile fields like access and login timestamps must not move the
 * hash. Before the hashableFields() narrowing, every authenticated
 * request updated a user's `access` field which fired
 * hook_entity_update and re-indexed the user with a new content_hash.
 * The import planner would then classify the user as create_revision
 * on the next apply, even though the meaningful payload (the name)
 * hadn't changed. The fix scopes the hash to the
 * same fields UserProvider ships in packages, so the hash matches what
 * the package actually carries and stays stable across login activity.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class GraphIndexerUserHashStabilityTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'system',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
    ]);
  }

  /**
   * Updating volatile fields leaves the user's content_hash unchanged.
   *
   * The packageable identity drives the hash, not request-time
   * bookkeeping such as the access or login timestamps.
   */
  public function testVolatileFieldChangesDoNotMoveUserHash(): void {
    $user = User::create([
      'name' => 'stable user',
      'mail' => 'stable@example.test',
      'preferred_langcode' => 'en',
      'timezone' => 'UTC',
      'status' => 1,
    ]);
    $user->save();

    $indexer = $this->container->get('content_graph.indexer');
    $database = $this->container->get('content_graph.database');

    $indexer->indexEntity($user);
    $rows = $database->rows('content_graph_entity', [
      'entity_type' => 'user',
      'uuid' => (string) $user->uuid(),
    ]);
    $hashBefore = $rows[0]['content_hash'] ?? NULL;
    $this->assertNotEmpty($hashBefore);

    // Simulate a login: Drupal core would update `access` and `login`
    // on each authenticated request and fire hook_entity_update.
    $user->setLastAccessTime(time() + 3600);
    $user->setLastLoginTime(time() + 3600);
    $user->save();
    $indexer->indexEntity($user);

    $rows = $database->rows('content_graph_entity', [
      'entity_type' => 'user',
      'uuid' => (string) $user->uuid(),
    ]);
    $hashAfter = $rows[0]['content_hash'] ?? NULL;

    $this->assertSame(
      $hashBefore,
      $hashAfter,
      'User hash must not move when only access/login change.',
    );
  }

  /**
   * Changing the email does not move the hash, since it is not packaged.
   *
   * If it did, every address change would plan the author as changed on
   * the next push while the package carried nothing different.
   */
  public function testEmailChangeDoesNotMoveUserHash(): void {
    $user = User::create(['name' => 'mail-user', 'mail' => 'before@example.test', 'status' => 1]);
    $user->save();

    $indexer = $this->container->get('content_graph.indexer');
    $database = $this->container->get('content_graph.database');
    $indexer->indexEntity($user);
    $hashBefore = $database->rows('content_graph_entity', ['entity_type' => 'user', 'uuid' => (string) $user->uuid()])[0]['content_hash'];

    $user->setEmail('after@example.test');
    $user->save();
    $indexer->indexEntity($user);
    $hashAfter = $database->rows('content_graph_entity', ['entity_type' => 'user', 'uuid' => (string) $user->uuid()])[0]['content_hash'];

    $this->assertSame($hashBefore, $hashAfter);
  }

  /**
   * Changing the personal settings does not move the hash either.
   *
   * They are not packaged, since only the account owner may view them.
   */
  public function testPersonalSettingsChangeDoesNotMoveUserHash(): void {
    $user = User::create(['name' => 'settings-user', 'timezone' => 'UTC', 'preferred_langcode' => 'en', 'status' => 1]);
    $user->save();

    $indexer = $this->container->get('content_graph.indexer');
    $database = $this->container->get('content_graph.database');
    $indexer->indexEntity($user);
    $hashBefore = $database->rows('content_graph_entity', ['entity_type' => 'user', 'uuid' => (string) $user->uuid()])[0]['content_hash'];

    $user->set('timezone', 'Pacific/Auckland');
    $user->set('preferred_langcode', 'de');
    $user->set('preferred_admin_langcode', 'de');
    $user->save();
    $indexer->indexEntity($user);
    $hashAfter = $database->rows('content_graph_entity', ['entity_type' => 'user', 'uuid' => (string) $user->uuid()])[0]['content_hash'];

    $this->assertSame($hashBefore, $hashAfter);
  }

  /**
   * Changing a packageable field moves the user's content_hash.
   *
   * The name is the identity the package carries, so changing it moves
   * the hash.
   */
  public function testPackageableFieldChangesMoveUserHash(): void {
    $user = User::create([
      'name' => 'before-name',
      'mail' => 'before@example.test',
      'preferred_langcode' => 'en',
      'timezone' => 'UTC',
      'status' => 1,
    ]);
    $user->save();

    $indexer = $this->container->get('content_graph.indexer');
    $database = $this->container->get('content_graph.database');

    $indexer->indexEntity($user);
    $hashBefore = $database->rows('content_graph_entity', [
      'entity_type' => 'user',
      'uuid' => (string) $user->uuid(),
    ])[0]['content_hash'];

    $user->setUsername('after-name');
    $user->save();
    $indexer->indexEntity($user);

    $hashAfter = $database->rows('content_graph_entity', [
      'entity_type' => 'user',
      'uuid' => (string) $user->uuid(),
    ])[0]['content_hash'];

    $this->assertNotSame(
      $hashBefore,
      $hashAfter,
      'User hash must change when name (a packageable field) changes.',
    );
  }

}
