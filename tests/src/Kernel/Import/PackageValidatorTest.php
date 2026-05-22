<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Import;

use Drupal\content_graph\Import\PackageValidatorInterface;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\content_graph\Package\PackageReaderInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests PackageValidator across good and tampered packages.
 */
#[Group('content_graph')]
final class PackageValidatorTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'content_graph_user',
    'field',
    'filter',
    'node',
    'system',
    'text',
    'user',
  ];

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
      'content_graph_snapshot',
    ]);
    $this->installConfig(['field', 'filter', 'node', 'system']);
  }

  /**
   * A package produced by the builder must pass validation cleanly.
   */
  public function testValidPackagePasses(): void {
    $path = $this->buildPackage();
    try {
      $reader = $this->container->get(PackageReaderInterface::class);
      $reader->open($path);
      try {
        $result = $this->container->get(PackageValidatorInterface::class)->validate($reader);
        $this->assertTrue($result['valid'], 'Builder output must validate. Errors: ' . implode(' | ', $result['errors']));
        $this->assertSame([], $result['errors']);
      } finally {
        $reader->close();
      }
    } finally {
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  /**
   * Mutating an entity payload after the fact must surface as a checksum error.
   */
  public function testChecksumMismatchAfterTamperFailsValidation(): void {
    $path = $this->buildPackage();
    try {
      // Tamper: rewrite one entity payload with extra bytes, leaving the
      // checksums.json untouched. A faithful validator must catch it.
      $tampered = $this->rewriteFirstEntityEntry($path);
      $this->assertTrue($tampered, 'Test fixture must have at least one entity entry to tamper.');

      $reader = $this->container->get(PackageReaderInterface::class);
      $reader->open($path);
      try {
        $result = $this->container->get(PackageValidatorInterface::class)->validate($reader);
        $this->assertFalse($result['valid']);
        $this->assertNotEmpty(array_filter(
          $result['errors'],
          static fn (string $e): bool => str_contains($e, 'Checksum mismatch'),
        ));
      } finally {
        $reader->close();
      }
    } finally {
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  /**
   * An entry name with `..` must be rejected as unsafe.
   */
  public function testPathTraversalEntryIsRejected(): void {
    $path = $this->buildPackage();
    try {
      // Plant an entry with a traversal sequence in the name.
      $zip = new \ZipArchive();
      $this->assertTrue($zip->open($path) === TRUE);
      $zip->addFromString('entities/../escape.json', '{"entity_type":"node","uuid":"x","bundle":"article"}');
      $zip->close();

      $reader = $this->container->get(PackageReaderInterface::class);
      $reader->open($path);
      try {
        $result = $this->container->get(PackageValidatorInterface::class)->validate($reader);
        $this->assertFalse($result['valid']);
        $this->assertNotEmpty(array_filter(
          $result['errors'],
          static fn (string $e): bool => str_contains($e, 'unsafe entry name'),
        ));
      } finally {
        $reader->close();
      }
    } finally {
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  /**
   * An entity payload missing required fields is flagged.
   */
  public function testEntityPayloadMissingFieldFails(): void {
    $path = $this->buildPackage();
    try {
      // Replace one entity payload with one missing `bundle`.
      $zip = new \ZipArchive();
      $this->assertTrue($zip->open($path) === TRUE);
      $entityEntries = $this->collectEntityEntries($zip);
      $this->assertNotEmpty($entityEntries);
      $target = $entityEntries[0];
      $bad = json_encode([
        'entity_type' => 'node',
        'uuid' => 'abc',
        // bundle deliberately omitted
      ]);
      $zip->deleteName($target);
      $zip->addFromString($target, $bad);
      $zip->close();

      $reader = $this->container->get(PackageReaderInterface::class);
      $reader->open($path);
      try {
        $result = $this->container->get(PackageValidatorInterface::class)->validate($reader);
        $this->assertFalse($result['valid']);
      } finally {
        $reader->close();
      }
    } finally {
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  /**
   * Builds a small valid package and returns its path.
   */
  private function buildPackage(): string {
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $author = User::create(['name' => 'val author', 'status' => 1]);
    $author->save();
    $node = Node::create([
      'type' => 'article',
      'title' => 'val node',
      'uid' => $author->id(),
      'status' => 1,
    ]);
    $node->save();
    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);

    $output = tempnam(sys_get_temp_dir(), 'cg-val-') . '.zip';
    if (file_exists($output)) {
      unlink($output);
    }
    $this->container->get(ContentPackageBuilderInterface::class)->build(
      roots: [['entity_type' => 'node', 'uuid' => $node->uuid()]],
      outputPath: $output,
    );
    return $output;
  }

  /**
   * Appends garbage bytes to the first entity entry; returns TRUE on success.
   */
  private function rewriteFirstEntityEntry(string $path): bool {
    $zip = new \ZipArchive();
    if ($zip->open($path) !== TRUE) {
      return FALSE;
    }
    $target = NULL;
    foreach ($this->collectEntityEntries($zip) as $name) {
      $target = $name;
      break;
    }
    if ($target === NULL) {
      $zip->close();
      return FALSE;
    }
    $original = $zip->getFromName($target);
    $zip->deleteName($target);
    $zip->addFromString($target, $original . ' /* tampered */');
    $zip->close();
    return TRUE;
  }

  /**
   * @return list<string>
   */
  private function collectEntityEntries(\ZipArchive $zip): array {
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
      $n = $zip->getNameIndex($i);
      if ($n !== FALSE && str_starts_with($n, 'entities/') && str_ends_with($n, '.json')) {
        $names[] = $n;
      }
    }
    return $names;
  }

}
