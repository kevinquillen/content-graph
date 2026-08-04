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
   * Missing settings yield no client rather than an exception.
   *
   * This deliberately reverses the original contract. Throwing here put
   * the failure at *container build*, because this is a factory service,
   * so enabling the module without settings broke every request and every
   * Drush command including ones that never touch Neo4j. `drush
   * php:eval` could not run at all.
   *
   * The intent behind the exception, that misconfiguration must not
   * silently do nothing, is preserved a layer up: the sync service logs an
   * explicit error the first time it is asked to work without a client,
   * and the Drush commands say so plainly. The condition stays loud
   * without being fatal to unrelated code.
   */
  public function testMissingSettingsYieldsNoClient(): void {
    $this->assertNull(Neo4jClientFactory::fromSettings(new Settings([])));
  }

  /**
   * An empty uri is treated the same as absent settings.
   */
  public function testEmptyUriYieldsNoClient(): void {
    $this->assertNull(Neo4jClientFactory::fromSettings(
      new Settings(['content_graph_neo4j' => ['uri' => '']]),
    ));
  }

  /**
   * A well-formed config builds a client.
   *
   * No connection is attempted yet: laudis builds the driver lazily on first
   * query, so a returned ClientInterface is the success signal we want.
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
