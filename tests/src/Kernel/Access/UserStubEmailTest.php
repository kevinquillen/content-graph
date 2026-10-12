<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Access;

use Drupal\content_graph\Access\PackageAccessChecker;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a package never carries an author's email address.
 *
 * PackageAccessChecker exempts user stubs, because checking them would
 * refuse nearly every send by non-administrators. That was only sound if
 * the stub carried nothing restricted, and it carried `mail`: an exporter
 * who may not see another account's email could download it in the zip,
 * and staging pushed it to the destination. This builds a real package as
 * such an exporter and searches every entry for the address.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class UserStubEmailTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * The author's address, distinctive so a match cannot be accidental.
   */
  private const AUTHOR_MAIL = 'private.author.7f3a@example.test';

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
   * The exporter passes the check, and the package holds no email.
   */
  public function testPackageCarriesNoAuthorEmail(): void {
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

    $this->createUser();
    $author = $this->createUser([], 'author');
    $author->setEmail(self::AUTHOR_MAIL)->save();
    $node = Node::create(['type' => 'page', 'title' => 'Authored page', 'status' => 1, 'uid' => $author->id()]);
    $node->save();
    $indexer = $this->container->get('content_graph.indexer');
    $indexer->indexEntity($author);
    $indexer->indexEntity($node);

    $exporter = $this->createUser(['access content', 'export content graph packages']);
    $this->assertFalse($author->get('mail')->access('view', $exporter), 'Precondition: the exporter may not see the address.');

    $roots = [['entity_type' => 'node', 'uuid' => (string) $node->uuid()]];
    $this->assertSame([], $this->container->get(PackageAccessChecker::class)->problems($roots, $exporter), 'The stub exemption lets the send proceed.');

    $path = tempnam(sys_get_temp_dir(), 'cg-mail-') . '.zip';
    try {
      $this->container->get(ContentPackageBuilderInterface::class)->build(roots: $roots, outputPath: $path);

      $zip = new \ZipArchive();
      $this->assertTrue($zip->open($path) === TRUE);
      $authorEntry = 'entities/user/' . $author->uuid() . '.json';
      $this->assertNotFalse($zip->locateName($authorEntry), 'Precondition: the author is packaged as a stub.');
      for ($i = 0; $i < $zip->numFiles; $i++) {
        $this->assertStringNotContainsString(self::AUTHOR_MAIL, (string) $zip->getFromIndex($i), (string) $zip->getNameIndex($i));
      }
      $zip->close();
    }
    finally {
      @unlink($path);
    }
  }

}
