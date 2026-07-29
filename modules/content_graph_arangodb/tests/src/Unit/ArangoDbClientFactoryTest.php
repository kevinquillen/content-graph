<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_arangodb\Unit;

use ArangoDBClient\Connection;
use Drupal\content_graph_arangodb\ArangoDbClientFactory;
use Drupal\Core\Site\Settings;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the ArangoDB client factory.
 *
 * Covers the settings validation paths without touching a real
 * ArangoDB server (the triagens client constructor doesn't actually
 * connect until first query).
 */
#[Group('content_graph_arangodb')]
final class ArangoDbClientFactoryTest extends TestCase {

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    parent::tearDown();
    new Settings([]);
  }

  /**
   * Tests that unconfigured settings throw a RuntimeException.
   */
  public function testMissingSettingsThrows(): void {
    new Settings([]);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('ArangoDB connection not configured');
    ArangoDbClientFactory::fromSettings(new Settings([]));
  }

  /**
   * Tests that an empty endpoint throws a RuntimeException.
   */
  public function testEmptyEndpointThrows(): void {
    new Settings(['content_graph_arangodb' => ['endpoint' => '']]);
    $this->expectException(\RuntimeException::class);
    ArangoDbClientFactory::fromSettings(
      new Settings(['content_graph_arangodb' => ['endpoint' => '']]),
    );
  }

  /**
   * Tests that valid settings return a Connection instance.
   */
  public function testValidSettingsReturnsConnection(): void {
    $settings = new Settings([
      'content_graph_arangodb' => [
        'endpoint' => 'tcp://localhost:8529',
        'username' => 'root',
        'password' => 'irrelevant-at-build-time',
        'database' => 'content_graph',
      ],
    ]);
    $connection = ArangoDbClientFactory::fromSettings($settings);
    // The Connection class is final (and connects lazily); type-check
    // is the success signal.
    $this->assertInstanceOf(Connection::class, $connection);
  }

}
