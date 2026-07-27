<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Package;

use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests chunked bulk export.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class ContentPackageBuilderChunkedTest extends KernelTestBase {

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
   * Chunked export splits entities across multiple pkg-NNNN.zip files.
   */
  public function testChunkedExportSplitsAcrossNumberedArchives(): void {
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $author = User::create(['name' => 'chunk author', 'status' => 1]);
    $author->save();

    // Create enough nodes that a chunk size of 2 produces multiple chunks.
    $nodes = [];
    for ($i = 0; $i < 5; $i++) {
      $node = Node::create([
        'type' => 'article',
        'title' => sprintf('chunk node %02d', $i),
        'uid' => $author->id(),
        'status' => 1,
      ]);
      $node->save();
      $nodes[] = $node;
    }

    $liveIndexer = $this->container->get('content_graph.live_indexer');
    foreach ($nodes as $node) {
      $liveIndexer->indexDependencyClosure($node);
    }

    $outputDir = sys_get_temp_dir() . '/cg-chunked-' . bin2hex(random_bytes(4));
    mkdir($outputDir);

    try {
      $builder = $this->container->get(ContentPackageBuilderInterface::class);
      $result = $builder->buildChunked(
        outputDir: $outputDir,
        chunkSize: 2,
        entityTypes: ['node'],
      );

      $this->assertGreaterThanOrEqual(3, count($result['chunks']), '5 entities at chunkSize=2 must yield at least 3 chunks.');
      // Closure-aware typed bulk pulls in the shared author user; the
      // cluster chunker replicates shared dependencies into each
      // chunk's cluster so chunks stay self-contained. Total entities
      // written across chunks therefore exceeds the unique node count.
      $this->assertGreaterThanOrEqual(
        5,
        $result['totals']['entities'],
        'Every node must appear in some chunk.',
      );
      $this->assertSame(0, $result['totals']['oversized']);

      foreach ($result['chunks'] as $idx => $report) {
        $expected = sprintf('%s/pkg-%04d.zip', $outputDir, $idx + 1);
        $this->assertSame($expected, $report['output_path']);
        $this->assertFileExists($expected);

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($expected) === TRUE);
        $manifest = json_decode($zip->getFromName('manifest.json'), TRUE);
        // Cluster-aware chunker: each chunk's manifest records the
        // cluster roots that drove its contents. Diagnostic-only;
        // applier doesn't read it.
        $this->assertNotEmpty(
          $manifest['roots'],
          'Chunk manifest carries the cluster roots that drove its contents.',
        );
        $graph = json_decode($zip->getFromName('graph.json'), TRUE);
        $this->assertSame('cluster_chunk', $graph['mode']);
        $this->assertTrue($graph['cluster_only'], 'Cluster-only flag present for cluster-chunker output.');
        $this->assertFalse($graph['chunk_oversized'], 'Test fixture stays within the soft cap.');
        $this->assertSame($idx + 1, $graph['chunk_index']);
        $zip->close();
      }
    } finally {
      foreach (glob($outputDir . '/*.zip') ?? [] as $f) {
        unlink($f);
      }
      if (is_dir($outputDir)) {
        rmdir($outputDir);
      }
    }
  }

  /**
   * Chunked export refuses to overwrite existing pkg-NNNN.zip files.
   */
  public function testChunkedExportRefusesToOverwrite(): void {
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $author = User::create(['name' => 'chunk author', 'status' => 1]);
    $author->save();
    $node = Node::create(['type' => 'article', 'title' => 'overwrite node', 'uid' => $author->id(), 'status' => 1]);
    $node->save();
    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);

    $outputDir = sys_get_temp_dir() . '/cg-chunked-' . bin2hex(random_bytes(4));
    mkdir($outputDir);
    // Plant a pkg-0001.zip with arbitrary contents.
    file_put_contents($outputDir . '/pkg-0001.zip', 'pre-existing');

    try {
      $builder = $this->container->get(ContentPackageBuilderInterface::class);
      $this->expectException(\RuntimeException::class);
      $this->expectExceptionMessageMatches('/Refusing to overwrite/');
      $builder->buildChunked(outputDir: $outputDir, chunkSize: 2, entityTypes: ['node']);
    } finally {
      foreach (glob($outputDir . '/*.zip') ?? [] as $f) {
        unlink($f);
      }
      if (is_dir($outputDir)) {
        rmdir($outputDir);
      }
    }
  }

}
