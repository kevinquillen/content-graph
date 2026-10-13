<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_bulk\Kernel;

use Drupal\content_graph\Access\PackageAccessChecker;
use Drupal\content_graph_access_test\Hook\RestrictedFileDownloadHooks;
use Drupal\content_graph_bulk\PackageBatch;
use Drupal\Core\File\FileSystemInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the batch checks access again when the build actually runs.
 *
 * The confirmation form checks before queueing, but the batch runs in a
 * later request, possibly long after if it is resumed, and walks the
 * closure afresh. Each test passes the queue-time check, changes
 * something the check depends on, and then runs the build, which must
 * refuse without writing a package. A control builds when nothing has
 * changed, so a build that always refused would fail too.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class PackageBatchAccessTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'content_graph_access_test',
    'content_graph_bulk',
    'field',
    'file',
    'filter',
    'node',
    'system',
    'text',
    'user',
    'views',
    'views_bulk_operations',
  ];

  /**
   * Private files directory on the real filesystem.
   *
   * The batch writes the package there, and ZipArchive cannot write to
   * the virtual filesystem the site directory lives on.
   */
  private string $privateDirectory;

  /**
   * The published node the root references.
   */
  private Node $related;

  /**
   * Roots naming the published root page.
   */
  private array $roots;

  /**
   * May export, view everything, and download the restricted file.
   */
  private UserInterface $exporter;

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem(): void {
    parent::setUpFilesystem();
    $this->privateDirectory = sys_get_temp_dir() . '/cg-batch-private-' . bin2hex(random_bytes(6));
    mkdir($this->privateDirectory, 0775, TRUE);
    $this->setSetting('file_private_path', $this->privateDirectory);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->container->get('file_system')->deleteRecursive($this->privateDirectory);
    parent::tearDown();
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('file');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
    ]);
    $this->installConfig(['field', 'file', 'filter', 'node', 'system']);

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_related',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'node'],
    ])->save();
    FieldConfig::create(['field_name' => 'field_related', 'entity_type' => 'node', 'bundle' => 'page'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_attachment',
      'entity_type' => 'node',
      'type' => 'file',
      'settings' => ['uri_scheme' => 'private'],
    ])->save();
    FieldConfig::create(['field_name' => 'field_attachment', 'entity_type' => 'node', 'bundle' => 'page'])->save();

    // User 1 is a superuser and would pass every check for the wrong reason.
    $this->createUser();
    $author = $this->createUser();

    $directory = rtrim(RestrictedFileDownloadHooks::RESTRICTED_PREFIX, '/');
    $this->container->get('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    $uri = RestrictedFileDownloadHooks::RESTRICTED_PREFIX . 'board-minutes.txt';
    file_put_contents($uri, 'Minutes');
    $file = File::create(['uri' => $uri, 'uid' => $author->id(), 'status' => 1]);
    $file->save();

    $this->related = Node::create(['type' => 'page', 'title' => 'Related', 'status' => 1, 'uid' => $author->id()]);
    $this->related->save();
    $root = Node::create([
      'type' => 'page',
      'title' => 'Published root',
      'status' => 1,
      'uid' => $author->id(),
      'field_related' => ['target_id' => $this->related->id()],
      'field_attachment' => ['target_id' => $file->id()],
    ]);
    $root->save();

    foreach ([$author, $file, $this->related, $root] as $entity) {
      $this->container->get('content_graph.indexer')->indexEntity($entity);
    }

    $this->roots = [['entity_type' => 'node', 'uuid' => (string) $root->uuid()]];
    $this->exporter = $this->createUser([
      'access content',
      'export content graph packages',
      RestrictedFileDownloadHooks::PERMISSION,
    ]);
    $this->setCurrentUser($this->exporter);
  }

  /**
   * With nothing changed, the build writes the package.
   */
  public function testBuildsWhenNothingChanged(): void {
    $this->assertQueueTimeCheckPasses(TRUE);

    $results = $this->runBuild(TRUE);

    $this->assertArrayNotHasKey('error', $results);
    $this->assertFileExists($results['path']);
  }

  /**
   * A referenced node hidden after queueing refuses the build.
   */
  public function testReferenceHiddenAfterQueueingIsRefused(): void {
    $this->assertQueueTimeCheckPasses(FALSE);

    $this->related->setUnpublished()->save();
    $this->container->get('content_graph.indexer')->indexEntity($this->related);

    $this->assertRefused($this->runBuild(FALSE), '"Published root"');
  }

  /**
   * Losing the export permission after queueing refuses the build.
   */
  public function testExportPermissionRevokedAfterQueueingIsRefused(): void {
    $this->assertQueueTimeCheckPasses(FALSE);

    $this->revoke('export content graph packages');

    $this->assertRefused($this->runBuild(FALSE), 'permission to export');
  }

  /**
   * Losing download access to a private file after queueing refuses it.
   *
   * Only while private bytes are included: without them the same build
   * still goes through.
   */
  public function testPrivateFileAccessRevokedAfterQueueingIsRefused(): void {
    $this->assertQueueTimeCheckPasses(TRUE);

    $this->revoke(RestrictedFileDownloadHooks::PERMISSION);

    $this->assertRefused($this->runBuild(TRUE), 'cannot download');
    $this->assertFileExists($this->runBuild(FALSE)['path']);
  }

  /**
   * Asserts the selection passes the check the form makes before queueing.
   */
  private function assertQueueTimeCheckPasses(bool $includePrivate): void {
    $this->assertSame([], $this->container->get(PackageAccessChecker::class)->problems($this->roots, $this->exporter, $includePrivate));
  }

  /**
   * Runs the batch operation as the batch page would, returning its results.
   *
   * Access decisions are memoized per request, and the batch runs in a
   * fresh one, so the caches are reset first to stand in for that.
   */
  private function runBuild(bool $includePrivate): array {
    $this->container->get('content_graph.access_wrapper')->reset();
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();
    $this->container->get('entity_type.manager')->getAccessControlHandler('file')->resetCache();

    $context = ['results' => []];
    $this->container->get(PackageBatch::class)->build($this->roots, $includePrivate, $context);

    return $context['results'];
  }

  /**
   * Asserts the build was refused with the reason, and wrote nothing.
   */
  private function assertRefused(array $results, string $reason): void {
    $this->assertStringContainsString($reason, $results['error'] ?? '');
    $this->assertArrayNotHasKey('path', $results);
    $this->assertSame([], glob($this->privateDirectory . '/cg-promote/*.zip') ?: []);
  }

  /**
   * Revokes a permission from the exporter's role.
   */
  private function revoke(string $permission): void {
    foreach ($this->exporter->getRoles(TRUE) as $roleId) {
      Role::load($roleId)->revokePermission($permission)->save();
    }
  }

}
