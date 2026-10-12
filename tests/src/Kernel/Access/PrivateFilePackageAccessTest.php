<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Access;

use Drupal\content_graph\Access\PackageAccessChecker;
use Drupal\content_graph\Form\ContentGraphPromoteForm;
use Drupal\content_graph_access_test\Hook\RestrictedFileDownloadHooks;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AccountInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Tests that private file bytes are packaged only if they could be served.
 *
 * Entity access on a private file covers core's rule, that the viewer can
 * see something referencing it, but any module can refuse the download in
 * hook_file_download(), and the package builder reads the bytes straight
 * off disk. With private bytes opted in, a sender could take a file the
 * site would refuse to serve them. Each refusal is paired with a case
 * that must still go through, so a check refusing every private file, or
 * asking about files the package will not carry, fails as well.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class PrivateFilePackageAccessTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'content_graph_access_test',
    'field',
    'file',
    'filter',
    'node',
    'system',
    'text',
    'user',
  ];

  /**
   * A published page holding the restricted private file.
   */
  private Node $restrictedPage;

  /**
   * A published page holding a private file anyone viewing it may download.
   */
  private Node $openPage;

  /**
   * May export and view the pages, but not download the restricted file.
   */
  private AccountInterface $exporter;

  /**
   * Private files directory on the real filesystem.
   *
   * ZipArchive reads asset bytes by path, and cannot read the virtual
   * filesystem the site directory lives on.
   */
  private string $privateDirectory;

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem(): void {
    parent::setUpFilesystem();
    $this->privateDirectory = sys_get_temp_dir() . '/cg-private-' . bin2hex(random_bytes(6));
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

    // User 1 is a superuser and would pass every check for the wrong reason.
    $this->createUser();
    $author = $this->createUser();
    $this->restrictedPage = $this->createPage('Quarterly report', $author, RestrictedFileDownloadHooks::RESTRICTED_PREFIX . 'board-minutes.txt');
    $this->openPage = $this->createPage('Press kit', $author, 'private://open/press-kit.txt');

    $this->exporter = $this->createUser(['access content', 'export content graph packages']);
  }

  /**
   * A file the hook refuses blocks the package once its bytes are included.
   *
   * The problem names the visible page and field, never the file.
   */
  public function testRefusedDownloadBlocksPackageWithPrivateBytes(): void {
    $this->assertTrue($this->fileOf($this->restrictedPage)->access('view', $this->exporter), 'Precondition: entity access alone lets the file through.');

    $problems = $this->checker()->problems($this->roots($this->restrictedPage), $this->exporter, TRUE);

    $this->assertSame(
      [sprintf('Content "Quarterly report" (%s) cannot be sent with private files: its field_attachment field holds a file you cannot download.', $this->restrictedPage->uuid())],
      $problems,
    );
    $this->assertStringNotContainsString('board-minutes', $problems[0]);

    $mayDownload = $this->createUser([
      'access content',
      'export content graph packages',
      RestrictedFileDownloadHooks::PERMISSION,
    ]);
    $this->assertSame([], $this->checker()->problems($this->roots($this->restrictedPage), $mayDownload, TRUE));
  }

  /**
   * Without private bytes, the file is metadata only and the hook is moot.
   */
  public function testHookIsNotConsultedWhenPrivateBytesAreLeftOut(): void {
    $this->assertSame([], $this->checker()->problems($this->roots($this->restrictedPage), $this->exporter));
  }

  /**
   * A private file core and every module would serve goes through.
   */
  public function testDownloadablePrivateFileIsAllowed(): void {
    $this->assertSame([], $this->checker()->problems($this->roots($this->openPage), $this->exporter, TRUE));
  }

  /**
   * The hook is asked about the sender, and the current user is restored.
   *
   * Implementations read the current user, so without the switch a check
   * run while someone else is logged in would answer for them.
   */
  public function testHookAnswersForTheSenderNotTheCurrentUser(): void {
    $administrator = $this->createUser([RestrictedFileDownloadHooks::PERMISSION]);
    $this->setCurrentUser($administrator);

    $this->assertNotSame([], $this->checker()->problems($this->roots($this->restrictedPage), $this->exporter, TRUE));
    $this->assertSame($administrator->id(), $this->container->get('current_user')->id());
  }

  /**
   * The promote form refuses the build only when the box is ticked.
   */
  public function testPromoteFormPassesThePrivateBytesChoice(): void {
    $state = $this->submitPromote(TRUE);

    $this->assertNull($state->getResponse(), 'No package may be streamed.');
    $errors = array_map('strval', $this->container->get('messenger')->deleteByType('error'));
    $this->assertCount(1, $errors);
    $this->assertStringContainsString('"Quarterly report"', $errors[0]);

    $this->assertInstanceOf(BinaryFileResponse::class, $this->submitPromote(FALSE)->getResponse());
  }

  /**
   * Submits the promote form's build button for the restricted page.
   */
  private function submitPromote(bool $includePrivate): FormState {
    $this->setCurrentUser($this->exporter);
    $state = (new FormState())->setValues([
      'roots' => 'node:' . $this->restrictedPage->uuid(),
      'include_private' => $includePrivate,
      'op' => 'Build & download package',
    ]);
    $this->container->get('form_builder')->submitForm(ContentGraphPromoteForm::class, $state);

    return $state;
  }

  /**
   * Creates and indexes a published page holding a new private file.
   */
  private function createPage(string $title, AccountInterface $author, string $uri): Node {
    $directory = dirname($uri);
    $this->container->get('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    file_put_contents($uri, 'Contents of ' . basename($uri));
    $file = File::create(['uri' => $uri, 'uid' => $author->id(), 'status' => 1]);
    $file->save();

    $page = Node::create([
      'type' => 'page',
      'title' => $title,
      'status' => 1,
      'uid' => $author->id(),
      'field_attachment' => ['target_id' => $file->id()],
    ]);
    $page->save();

    $indexer = $this->container->get('content_graph.indexer');
    foreach ([$author, $file, $page] as $entity) {
      $indexer->indexEntity($entity);
    }

    return $page;
  }

  /**
   * Returns the file a page holds.
   */
  private function fileOf(Node $page): File {
    return $page->get('field_attachment')->entity;
  }

  /**
   * Returns the checker under test.
   */
  private function checker(): PackageAccessChecker {
    return $this->container->get(PackageAccessChecker::class);
  }

  /**
   * Builds the root list for one page.
   */
  private function roots(Node $page): array {
    return [['entity_type' => 'node', 'uuid' => (string) $page->uuid()]];
  }

}
