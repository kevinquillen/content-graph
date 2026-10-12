<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_bulk\Kernel;

use Drupal\content_graph_access_test\Hook\RestrictedFileDownloadHooks;
use Drupal\content_graph_bulk\Form\PromoteSelectionForm;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Form\FormState;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the bulk build checks private files when it will carry them.
 *
 * The confirmation's checkbox decides whether private bytes are packaged,
 * so the access check has to be told the same thing: ticked, a file the
 * operator may not download refuses the build; unticked, the same
 * selection goes through, since the package holds no bytes to protect.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class PromoteSelectionPrivateFileTest extends KernelTestBase {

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
   * Roots naming a page that holds the restricted file.
   */
  private array $roots;

  /**
   * Private files directory on the real filesystem.
   *
   * The batch writes the package there, and ZipArchive cannot write to
   * the virtual filesystem the site directory lives on.
   */
  private string $privateDirectory;

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem(): void {
    parent::setUpFilesystem();
    $this->privateDirectory = sys_get_temp_dir() . '/cg-bulk-private-' . bin2hex(random_bytes(6));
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
      'field_name' => 'field_attachment',
      'entity_type' => 'node',
      'type' => 'file',
      'settings' => ['uri_scheme' => 'private'],
    ])->save();
    FieldConfig::create(['field_name' => 'field_attachment', 'entity_type' => 'node', 'bundle' => 'page'])->save();

    $this->createUser();
    $author = $this->createUser();
    $directory = rtrim(RestrictedFileDownloadHooks::RESTRICTED_PREFIX, '/');
    $this->container->get('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    $uri = RestrictedFileDownloadHooks::RESTRICTED_PREFIX . 'board-minutes.txt';
    file_put_contents($uri, 'Minutes');
    $file = File::create(['uri' => $uri, 'uid' => $author->id(), 'status' => 1]);
    $file->save();
    $page = Node::create([
      'type' => 'page',
      'title' => 'Quarterly report',
      'status' => 1,
      'uid' => $author->id(),
      'field_attachment' => ['target_id' => $file->id()],
    ]);
    $page->save();
    $indexer = $this->container->get('content_graph.indexer');
    foreach ([$author, $file, $page] as $entity) {
      $indexer->indexEntity($entity);
    }

    $this->roots = [['entity_type' => 'node', 'uuid' => (string) $page->uuid()]];
    $this->setCurrentUser($this->createUser(['access content', 'export content graph packages']));
  }

  /**
   * Ticked, the build is refused and nothing is queued.
   */
  public function testIncludingPrivateBytesIsRefused(): void {
    $this->submit(TRUE);

    $errors = array_map('strval', $this->container->get('messenger')->messagesByType('error'));
    $this->assertCount(1, $errors);
    $this->assertStringContainsString('"Quarterly report"', $errors[0]);
    $this->assertSame([], batch_get(), 'No build may be queued.');
  }

  /**
   * Unticked, the same selection is built.
   */
  public function testLeavingPrivateBytesOutIsAllowed(): void {
    $this->submit(FALSE);

    $this->assertSame([], $this->container->get('messenger')->messagesByType('error'));
    $this->assertNotSame([], batch_get(), 'The build is queued.');
  }

  /**
   * Stores the selection and submits the confirmation.
   */
  private function submit(bool $includePrivate): void {
    $this->container->get('content_graph_bulk.selection_store')->set($this->roots);
    $state = (new FormState())->setValues(['include_private' => $includePrivate, 'op' => 'Build package']);
    $this->container->get('form_builder')->submitForm(PromoteSelectionForm::class, $state);
  }

}
