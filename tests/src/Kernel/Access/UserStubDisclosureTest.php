<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Access;

use Drupal\content_graph\Access\PackageAccessChecker;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a packaged author carries nothing restricted about the account.
 *
 * PackageAccessChecker exempts user stubs, because checking them would
 * refuse nearly every send by non-administrators. That is only sound if
 * the stub carries nothing restricted, and it carried `mail` and then the
 * owner-only personal settings: an exporter who may not see them could
 * download them in the zip, and staging pushed them to the destination.
 * These build a real package as such an exporter and read what it holds.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class UserStubDisclosureTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * The author's address, distinctive so a match cannot be accidental.
   */
  private const AUTHOR_MAIL = 'private.author.7f3a@example.test';

  /**
   * The author's timezone, rare enough that a match cannot be accidental.
   */
  private const AUTHOR_TIMEZONE = 'Pacific/Chatham';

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
   * The account the authored page belongs to.
   */
  private UserInterface $author;

  /**
   * May export packages, and see nothing private about the author.
   */
  private UserInterface $exporter;

  /**
   * Roots naming the authored page.
   */
  private array $roots;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
    ]);
    $this->installConfig(['filter', 'node', 'system']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();

    // User 1 is a superuser and would pass every check for the wrong reason.
    $this->createUser();
    $this->author = $this->createUser([], 'author');
    $this->author->setEmail(self::AUTHOR_MAIL);
    $this->author->set('timezone', self::AUTHOR_TIMEZONE);
    $this->author->set('preferred_langcode', 'en');
    $this->author->set('preferred_admin_langcode', 'en');
    $this->author->save();

    $node = Node::create(['type' => 'page', 'title' => 'Authored page', 'status' => 1, 'uid' => $this->author->id()]);
    $node->save();
    $indexer = $this->container->get('content_graph.indexer');
    $indexer->indexEntity($this->author);
    $indexer->indexEntity($node);

    $this->exporter = $this->createUser(['access content', 'export content graph packages']);
    $this->roots = [['entity_type' => 'node', 'uuid' => (string) $node->uuid()]];
    $this->assertSame([], $this->container->get(PackageAccessChecker::class)->problems($this->roots, $this->exporter), 'Precondition: the stub exemption lets the send proceed.');
  }

  /**
   * No entry in the package holds the author's email or timezone.
   */
  public function testPackageCarriesNoAuthorEmailOrTimezone(): void {
    foreach (['mail', 'timezone'] as $field) {
      $this->assertFalse($this->author->get($field)->access('view', $this->exporter), "Precondition: the exporter may not see $field.");
    }

    foreach ($this->buildEntries() as $name => $contents) {
      $this->assertStringNotContainsString(self::AUTHOR_MAIL, $contents, $name);
      $this->assertStringNotContainsString(self::AUTHOR_TIMEZONE, $contents, $name);
    }
  }

  /**
   * Every field on the stub is one anyone who may view the account sees.
   *
   * Guards the exemption itself rather than a list of known fields, so a
   * field added to the stub later fails here unless it is as public as
   * the account it belongs to.
   */
  public function testStubFieldsAreVisibleToAnyAccountViewer(): void {
    $viewer = $this->createUser(['access user profiles']);
    $this->assertTrue($this->author->access('view', $viewer), 'Precondition: the viewer may view the account.');

    $stub = json_decode($this->buildEntries()['entities/user/' . $this->author->uuid() . '.json'] ?? '', TRUE, flags: JSON_THROW_ON_ERROR);

    $this->assertNotSame([], $stub['fields']);
    foreach (array_keys($stub['fields']) as $field) {
      $this->assertTrue($this->author->get($field)->access('view', $viewer), "The stub carries $field, which an account viewer may not see.");
    }
  }

  /**
   * Builds the package as the exporter and returns its entries by name.
   *
   * @return array<string, string>
   *   Every zip entry's contents, keyed by entry name.
   */
  private function buildEntries(): array {
    $path = tempnam(sys_get_temp_dir(), 'cg-stub-') . '.zip';

    try {
      $this->setCurrentUser($this->exporter);
      $this->container->get(ContentPackageBuilderInterface::class)->build(roots: $this->roots, outputPath: $path);

      $zip = new \ZipArchive();
      $this->assertTrue($zip->open($path) === TRUE);
      $entries = [];
      for ($i = 0; $i < $zip->numFiles; $i++) {
        $entries[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
      }
      $zip->close();
    }
    finally {
      @unlink($path);
    }
    $this->assertArrayHasKey('entities/user/' . $this->author->uuid() . '.json', $entries, 'Precondition: the author is packaged as a stub.');

    return $entries;
  }

}
