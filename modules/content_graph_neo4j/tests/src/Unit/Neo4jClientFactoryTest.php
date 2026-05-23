<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_neo4j\Unit;

use Drupal\content_graph_neo4j\Neo4jClientFactory;
use Drupal\Core\Site\Settings;
use Laudis\Neo4j\Contracts\ClientInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the Neo4j client factory.
 *
 * Covers settings validation paths without touching a real Neo4j
 * server. Connection success/failure against a live Neo4j is tested
 * in the kernel suite (skipped on CI without CONTENT_GRAPH_NEO4J_TEST_URI).
 */
#[Group('content_graph_neo4j')]
final class Neo4jClientFactoryTest extends TestCase {

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    parent::tearDown();
    new Settings([]);
  }

  /**
   * Missing $settings block fails loudly at first use.
   */
  public function testMissingSettingsThrows(): void {
    new Settings([]);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Neo4j connection not configured');
    Neo4jClientFactory::fromSettings(new Settings([]));
  }

  /**
   * Empty `uri` is treated as misconfiguration.
   */
  public function testEmptyUriThrows(): void {
    new Settings(['content_graph_neo4j' => ['uri' => '']]);
    $this->expectException(\RuntimeException::class);
    Neo4jClientFactory::fromSettings(
      new Settings(['content_graph_neo4j' => ['uri' => '']]),
    );
  }

  /**
   * A well-formed config builds a client (no connection attempt yet —
   * laudis builds the driver lazily on first query, so just having the
   * factory return a ClientInterface is the success signal we want).
   */
  public function testValidSettingsReturnsClient(): void {
    $settings = new Settings([
      'content_graph_neo4j' => [
        'uri' => 'bolt://localhost:7687',
        'username' => 'neo4j',
        'password' => 'irrelevant-for-build',
      ],
    ]);
    $client = Neo4jClientFactory::fromSettings($settings);
    $this->assertInstanceOf(ClientInterface::class, $client);
  }

}
