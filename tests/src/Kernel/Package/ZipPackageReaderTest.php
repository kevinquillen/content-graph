<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Package;

use Drupal\content_graph\Package\Asset;
use Drupal\content_graph\Package\PackageWriterInterface;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\content_graph\Package\PackageReaderInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests round-tripping a package: write with builder, read with reader.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class ZipPackageReaderTest extends KernelTestBase {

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
   * Reader exposes manifest, graph, checksums, and entity iteration.
   */
  public function testReadsPackageWrittenByBuilder(): void {
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $author = User::create(['name' => 'reader author', 'status' => 1]);
    $author->save();
    $node = Node::create([
      'type' => 'article',
      'title' => 'reader node',
      'uid' => $author->id(),
      'status' => 1,
    ]);
    $node->save();
    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);

    $builder = $this->container->get(ContentPackageBuilderInterface::class);
    $output = tempnam(sys_get_temp_dir(), 'cg-read-') . '.zip';
    if (file_exists($output)) {
      unlink($output);
    }

    try {
      $report = $builder->build(
        roots: [['entity_type' => 'node', 'uuid' => $node->uuid()]],
        outputPath: $output,
      );
      $this->assertFileExists($output);

      $reader = $this->container->get(PackageReaderInterface::class);
      $reader->open($output);
      try {
        $manifest = $reader->getManifest();
        $this->assertSame($report['package_uuid'], $manifest['package_uuid']);
        $this->assertSame($report['counts']['entities'], $manifest['counts']['entities']);

        $graph = $reader->getGraph();
        $this->assertSame($node->uuid(), $graph['roots'][0]['uuid']);

        $checksums = $reader->getChecksums();
        $this->assertSame('sha256', $checksums['algorithm']);
        $this->assertArrayHasKey('manifest.json', $checksums['files']);
        $this->assertArrayHasKey('graph.json', $checksums['files']);

        $payloads = [];
        foreach ($reader->iterateEntities() as $entry) {
          $payloads[$entry['path']] = $entry['payload'];
        }
        $this->assertGreaterThan(0, count($payloads));

        $nodePath = 'entities/node/' . $node->uuid() . '.json';
        $this->assertArrayHasKey($nodePath, $payloads);
        $this->assertSame($node->uuid(), $payloads[$nodePath]['uuid']);
        $this->assertSame('article', $payloads[$nodePath]['bundle']);

        $userPath = 'entities/user/' . $author->uuid() . '.json';
        $this->assertArrayHasKey($userPath, $payloads);
        $this->assertTrue($payloads[$userPath]['user_stub'] ?? FALSE);

        $entries = $reader->listEntries();
        $this->assertContains('manifest.json', $entries);
        $this->assertContains('graph.json', $entries);
        $this->assertContains('checksums.json', $entries);
      } finally {
        $reader->close();
      }
    } finally {
      if (file_exists($output)) {
        unlink($output);
      }
    }
  }

  /**
   * Reader extracts asset bytes to disk.
   */
  public function testExtractsAssetBytesToDisk(): void {
    $writer = $this->container->get(PackageWriterInterface::class);
    $output = tempnam(sys_get_temp_dir(), 'cg-asset-read-') . '.zip';
    if (file_exists($output)) {
      unlink($output);
    }
    $assetSrc = tempnam(sys_get_temp_dir(), 'cg-asset-src-');
    $bytes = 'asset bytes for reader test';
    file_put_contents($assetSrc, $bytes);
    $assetHash = hash('sha256', $bytes);
    $asset = new Asset(
      fileUuid: 'file-uuid-1',
      sha256: $assetHash,
      size: strlen($bytes),
      mime: 'text/plain',
      filename: 'asset.txt',
      uri: 'public://asset.txt',
      realPath: $assetSrc,
    );

    $writer->open($output);
    $writer->writeGraph(['roots' => []]);
    $writer->writeAsset($asset);
    $writer->writeManifest(['schema' => 'm']);
    $writer->close();

    $reader = $this->container->get(PackageReaderInterface::class);
    $reader->open($output);
    $dest = tempnam(sys_get_temp_dir(), 'cg-asset-dest-');
    try {
      $assetPaths = $reader->listAssetPaths();
      $this->assertContains('assets/sha256/' . $assetHash, $assetPaths);

      $extracted = $reader->extractAssetTo('assets/sha256/' . $assetHash, $dest);
      $this->assertTrue($extracted);
      $this->assertSame($bytes, file_get_contents($dest));

      $missing = $reader->extractAssetTo('assets/sha256/does-not-exist', $dest);
      $this->assertFalse($missing);
    } finally {
      $reader->close();
      foreach ([$output, $assetSrc, $dest] as $path) {
        if (file_exists($path)) {
          @unlink($path);
        }
      }
    }
  }

  /**
   * Open() on a nonexistent file fails loudly.
   */
  public function testOpenMissingFileThrows(): void {
    $reader = $this->container->get(PackageReaderInterface::class);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessageMatches('/not found/');
    $reader->open(sys_get_temp_dir() . '/cg-does-not-exist-' . bin2hex(random_bytes(4)) . '.zip');
  }

}
