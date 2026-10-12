<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_staging\Kernel;

use Drupal\content_graph\Access\PackageAccessDeniedException;
use Drupal\content_graph\Import\Async\AsyncRemoteImportClientInterface;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\content_graph_staging\Dispatch\StagingDispatcherInterface;
use Drupal\content_graph_staging\Entity\StagingDestination;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\key\Entity\Key;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that dispatch refuses a package carrying what the sender cannot see.
 *
 * The root was viewable, so the dispatcher's root check passed, and the
 * builder then packaged the unpublished node the root referenced and
 * pushed it to the destination. Refusal has to happen before the build:
 * the stub builder throws if it is reached, and the stub client records
 * any push, so a check placed after either would show up here.
 */
#[Group('content_graph_staging')]
#[RunTestsInSeparateProcesses]
final class DispatchPackageAccessTest extends KernelTestBase {

  use UserCreationTrait;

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
   * A published root referencing an unpublished node.
   */
  private Node $rootNode;

  /**
   * The stub remote client, to tell whether anything was pushed.
   */
  private StubAsyncRemoteImportClient $client;

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem(): void {
    parent::setUpFilesystem();
    $privateDir = $this->siteDirectory . '/private';
    if (!is_dir($privateDir)) {
      mkdir($privateDir, 0775, TRUE);
    }
    $this->setSetting('file_private_path', $privateDir);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('content_graph_staging', ['content_graph_staging_dispatch']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
    ]);
    $this->installConfig(['key', 'content_graph_staging', 'field', 'filter', 'node', 'trash']);
    $this->installSchema('node', ['node_access']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_related',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'node'],
    ])->save();
    FieldConfig::create(['field_name' => 'field_related', 'entity_type' => 'node', 'bundle' => 'page'])->save();

    // User 1 is a superuser and would pass every check for the wrong reason.
    $this->createUser();
    $author = $this->createUser();

    $hidden = Node::create(['type' => 'page', 'title' => 'Unpublished', 'status' => 0, 'uid' => $author->id()]);
    $hidden->save();
    $this->rootNode = Node::create([
      'type' => 'page',
      'title' => 'Published root',
      'status' => 1,
      'uid' => $author->id(),
      'field_related' => ['target_id' => $hidden->id()],
    ]);
    $this->rootNode->save();
    $indexer = $this->container->get('content_graph.indexer');
    foreach ([$author, $hidden, $this->rootNode] as $entity) {
      $indexer->indexEntity($entity);
    }

    Key::create([
      'id' => 'stg_pwd',
      'label' => 'Staging password',
      'key_type' => 'authentication',
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => 'secret-pw'],
    ])->save();
    StagingDestination::create([
      'id' => 'staging_a',
      'label' => 'Staging A',
      'base_url' => 'https://staging.example.com',
      'auth_username' => 'editor',
      'key_id' => 'stg_pwd',
      'timeout_seconds' => 30,
    ])->save();

    $this->client = new StubAsyncRemoteImportClient();
    $this->client->setNextResponse([
      'job_uuid' => 'job-1',
      'status_token' => 'tok-1',
      'status_url' => 'https://staging.example.com/content-graph/import-job/job-1',
    ]);
    $this->container->set('content_graph.import.async.remote_client', $this->client);
    $this->container->set(AsyncRemoteImportClientInterface::class, $this->client);
  }

  /**
   * Dispatch is refused before anything is built or pushed.
   */
  public function testDispatchRefusesHiddenDependency(): void {
    $this->useBuilderThatMustNotRun();
    $this->setCurrentUser($this->createUser(['send content graph to staging', 'access content']));

    try {
      $this->dispatcher()->dispatch($this->roots(), 'staging_a', NULL);
      $this->fail('The dispatch went ahead.');
    }
    catch (PackageAccessDeniedException $e) {
      $this->assertStringContainsString('"Published root"', $e->getMessage());
      $this->assertStringNotContainsString('Unpublished', $e->getMessage());
    }

    $this->assertNull($this->client->lastOperatorUuid, 'Nothing may reach the destination.');
  }

  /**
   * Preview is refused the same way, since it also ships the package.
   */
  public function testPreviewRefusesHiddenDependency(): void {
    $this->useBuilderThatMustNotRun();
    $this->setCurrentUser($this->createUser(['send content graph to staging', 'access content']));

    $this->expectException(PackageAccessDeniedException::class);
    $this->dispatcher()->preview($this->roots(), 'staging_a');
  }

  /**
   * A sender who can see the whole package dispatches as before.
   */
  public function testSenderWhoCanSeeEverythingDispatches(): void {
    $builder = new StubPackageBuilder();
    $this->container->set('content_graph.package.builder', $builder);
    $this->container->set(ContentPackageBuilderInterface::class, $builder);
    $this->setCurrentUser($this->createUser([
      'send content graph to staging',
      'access content',
      'bypass node access',
      'access user profiles',
    ]));

    $result = $this->dispatcher()->dispatch($this->roots(), 'staging_a', NULL);

    $this->assertTrue($result->isSuccess(), $result->error ?? 'dispatch should succeed');
  }

  /**
   * Swaps in a builder that fails the test if the dispatcher reaches it.
   */
  private function useBuilderThatMustNotRun(): void {
    $builder = new StubPackageBuilder();
    $builder->setNextException(new \LogicException('The package was built for a sender who may not see it.'));
    $this->container->set('content_graph.package.builder', $builder);
    $this->container->set(ContentPackageBuilderInterface::class, $builder);
  }

  /**
   * Returns the dispatcher, built after the stubs are in place.
   */
  private function dispatcher(): StagingDispatcherInterface {
    return $this->container->get(StagingDispatcherInterface::class);
  }

  /**
   * Returns the root list for the published root.
   */
  private function roots(): array {
    return [['entity_type' => 'node', 'uuid' => (string) $this->rootNode->uuid()]];
  }

}
