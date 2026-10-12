<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Package;

use Drupal\content_graph\ContentGraphProviderManagerInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that provider plugins route serialization through the package layer.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class ProviderPackageSerializationTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'field',
    'filter',
    'node',
    'system',
    'text',
    'user',
  ];

  /**
   * The content graph provider plugin manager.
   */
  private ContentGraphProviderManagerInterface $providerManager;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['field', 'filter', 'node', 'system']);
    $this->providerManager = $this->container->get(ContentGraphProviderManagerInterface::class);
  }

  /**
   * Non-overriding providers must return the generic serializer payload.
   */
  public function testDefaultProviderDelegatesToGenericSerializer(): void {
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $author = User::create(['name' => 'provider author', 'status' => 1]);
    $author->save();
    $node = Node::create([
      'type' => 'article',
      'title' => 'provider node',
      'uid' => $author->id(),
      'status' => 1,
    ]);
    $node->save();

    $provider = $this->providerManager->getProviderForEntity($node);
    $this->assertNotNull($provider, 'A provider must claim the node.');
    $payload = $provider->serializeForPackage($node);

    $this->assertSame('node', $payload['entity_type']);
    $this->assertSame('article', $payload['bundle']);
    $this->assertSame((string) $node->uuid(), $payload['uuid']);
    $this->assertArrayHasKey('title', $payload['fields']);
  }

  /**
   * UserProvider must strip account material and mark stubs.
   */
  public function testUserProviderStripsAccountFieldsAndMarksStub(): void {
    $user = User::create([
      'name' => 'stripped user',
      'mail' => 'stripped@example.test',
      'pass' => 'should-not-leak',
      'preferred_langcode' => 'en',
      'preferred_admin_langcode' => 'en',
      'timezone' => 'Pacific/Auckland',
      'status' => 1,
    ]);
    $user->save();

    $provider = $this->providerManager->getProviderForEntity($user);
    $this->assertNotNull($provider, 'UserProvider must claim user entities.');
    $payload = $provider->serializeForPackage($user);

    $kept = array_keys($payload['fields']);
    $this->assertEqualsCanonicalizing(['uuid', 'name'], $kept, 'Only the identity may travel: PackageAccessChecker exempts stubs on that basis.');
    $this->assertNotContains('mail', $kept, 'Email must not travel: PackageAccessChecker exempts stubs on that basis.');
    $this->assertNotContains('pass', $kept, 'Password must not survive the user stub strip.');
    $this->assertNotContains('roles', $kept, 'Role assignments must not be packaged.');
    $this->assertNotContains('init', $kept);
    $this->assertNotContains('login', $kept);
    $this->assertNotContains('access', $kept);
    $this->assertNotContains('status', $kept, 'Importer is responsible for landing stubs blocked.');

    $this->assertTrue($payload['user_stub'], 'Packaged user payloads must carry the stub marker.');
  }

}
