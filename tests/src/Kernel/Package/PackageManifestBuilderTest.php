<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Package;

use Drupal\content_graph\Package\PackageManifestBuilder;
use Drupal\content_graph\Package\PackageManifestBuilderInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests manifest.json assembly for promotion packages.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class PackageManifestBuilderTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['content_graph', 'system'];

  /**
   * Manifest must carry schema, source site UUID, counts, and requires block.
   */
  public function testBuildEmitsExpectedShape(): void {
    $builder = $this->container->get(PackageManifestBuilderInterface::class);

    $manifest = $builder->build(
      packageUuid: 'pkg-uuid-1234',
      roots: [['entity_type' => 'node', 'uuid' => 'root-uuid']],
      requires: [
        'modules' => ['node', 'user'],
        'bundles' => [['entity_type' => 'node', 'bundle' => 'article']],
        'fields' => [],
      ],
      entityCount: 4,
      edgeCount: 3,
      assetCount: 1,
      createdTimestamp: 1716321600,
      createdByUuid: 'operator-uuid',
      sourceSiteUuid: 'site-uuid-abc',
      sourceBaseUrl: 'https://source.example.test',
      warnings: ['private file skipped'],
    );

    $this->assertSame(PackageManifestBuilderInterface::SCHEMA, $manifest['schema']);
    $this->assertSame(PackageManifestBuilder::PACKAGE_SCHEMA_VERSION, $manifest['schema_version']);
    $this->assertSame('pkg-uuid-1234', $manifest['package_uuid']);
    $this->assertSame('site-uuid-abc', $manifest['source_site_uuid']);
    $this->assertSame('https://source.example.test', $manifest['source_base_url']);
    $this->assertSame(1716321600, $manifest['created']);
    $this->assertSame('operator-uuid', $manifest['created_by_uuid']);
    $this->assertSame(['entities' => 4, 'edges' => 3, 'assets' => 1], $manifest['counts']);
    $this->assertSame('sha256', $manifest['hash_algorithm']);
    $this->assertSame(['node', 'user'], $manifest['requires']['modules']);
    $this->assertSame(['private file skipped'], $manifest['warnings']);
  }

}
