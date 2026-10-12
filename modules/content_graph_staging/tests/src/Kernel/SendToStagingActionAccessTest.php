<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_staging\Kernel;

use Drupal\content_graph\TrashAwareLoader;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers who may send what.
 *
 * The permission decides who may dispatch; the entity decides what. Both
 * have to be consulted here, because core's bulk form calls the action's
 * access() per row and hides the ones it refuses. Checking only the
 * permission means the action is offered on every row and the refusal
 * arrives later from the dispatcher, as an exception naming a uuid.
 *
 * `view` is the operation, matching what the dispatcher enforces on every
 * root. Agreeing with it is the point.
 */
#[Group('content_graph_staging')]
#[RunTestsInSeparateProcesses]
final class SendToStagingActionAccessTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'node',
    'key',
    'trash',
    'views',
    'views_bulk_operations',
    'content_graph',
    'content_graph_staging',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['key', 'content_graph_staging', 'filter', 'node', 'system', 'trash', 'user']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();

    $this->config('trash.settings')->set('enabled_entity_types', ['node' => []])->save();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('kernel')->rebuildContainer();
    $this->container = \Drupal::getContainer();

    // User 1 is a superuser and would pass every check for the wrong
    // reason, so it is created and then left alone.
    User::create(['name' => 'root', 'uid' => 1])->save();
  }

  /**
   * The send permission alone does not let you send live content.
   *
   * Entity access still applies: an account that cannot view a node has
   * no business shipping it to another environment.
   */
  public function testSendPermissionAloneCannotSendUnviewableContent(): void {
    $node = Node::create(['type' => 'page', 'title' => 'unpublished', 'status' => 0]);
    $node->save();

    $sender = $this->createUserWith(['send content graph to staging']);
    $this->assertFalse(
      $this->action()->access($node, $sender),
      'Unpublished content is not viewable without the permission for it.',
    );

    $viewer = $this->createUserWith([
      'send content graph to staging',
      'access content',
      'bypass node access',
    ]);
    $this->assertTrue($this->action()->access($node, $viewer));
  }

  /**
   * Entity access without the send permission is not enough either.
   */
  public function testViewAccessAloneCannotSend(): void {
    $node = Node::create(['type' => 'page', 'title' => 'published', 'status' => 1]);
    $node->save();

    $this->assertFalse(
      $this->action()->access($node, $this->createUserWith(['access content'])),
      'Being able to read content does not make you able to promote it.',
    );
  }

  /**
   * Promoting a deletion additionally requires `view deleted entities`.
   *
   * This is the combination that bites in practice. `access trash` puts
   * an operator on the trash listing where they can see and tick a row,
   * but Trash forbids `view` on a trashed entity without this permission,
   * and the dispatcher enforces `view` on every root. Without the check
   * here the action would be offered and then fail at push, complaining
   * about content the operator is looking straight at.
   */
  public function testPromotingDeletionNeedsViewDeletedEntities(): void {
    $node = Node::create(['type' => 'page', 'title' => 'trashed', 'status' => 1]);
    $node->save();
    $uuid = (string) $node->uuid();
    $node->delete();

    $trashed = $this->container->get(TrashAwareLoader::class)->loadByUuid('node', $uuid);
    $this->assertNotNull($trashed, 'Precondition: the entity is soft-deleted, not gone.');

    $withoutPermission = $this->createUserWith([
      'send content graph to staging',
      'access content',
      'access trash',
    ]);
    $this->assertFalse(
      $this->action()->access($trashed, $withoutPermission),
      'Seeing the trash listing is not the same as being allowed to send from it.',
    );

    $withPermission = $this->createUserWith([
      'send content graph to staging',
      'access content',
      'access trash',
      'view deleted entities',
    ]);
    $this->assertTrue(
      $this->action()->access($trashed, $withPermission),
      'With view access to deleted entities the deletion is dispatchable.',
    );
  }

  /**
   * Helper: the send action plugin for nodes.
   */
  private function action(): object {
    return $this->container->get('plugin.manager.action')
      ->createInstance('content_graph_staging_send:node');
  }

  /**
   * Helper: creates an account holding exactly these permissions.
   */
  private function createUserWith(array $permissions): User {
    static $index = 0;
    $roleId = 'test_role_' . $index++;
    $role = Role::create(['id' => $roleId, 'label' => $roleId]);
    foreach ($permissions as $permission) {
      $role->grantPermission($permission);
    }
    $role->save();

    $user = User::create([
      'name' => $roleId . '_user',
      'status' => 1,
      'roles' => [$roleId],
    ]);
    $user->save();
    return $user;
  }

}
