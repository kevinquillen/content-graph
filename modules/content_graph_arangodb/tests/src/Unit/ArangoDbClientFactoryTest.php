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
   * Missing settings yield no client rather than an exception.
   *
   * This deliberately reverses the original contract. Throwing here put
   * the failure at *container build*, because this is a factory service,
   * so enabling the module without settings broke every request and every
   * Drush command including ones that never touch ArangoDB. `drush
   * php:eval` could not run at all.
   *
   * The intent behind the exception, that misconfiguration must not
   * silently do nothing, is preserved a layer up: the sync service logs an
   * explicit error the first time it is asked to work without a client,
   * and the Drush commands say so plainly. The condition stays loud
   * without being fatal to unrelated code.
   */
  public function testMissingSettingsYieldsNoClient(): void {
    $this->assertNull(ArangoDbClientFactory::fromSettings(new Settings([])));
  }

  /**
   * An empty endpoint is treated the same as absent settings.
   */
  public function testEmptyEndpointYieldsNoClient(): void {
    $this->assertNull(ArangoDbClientFactory::fromSettings(
      new Settings(['content_graph_arangodb' => ['endpoint' => '']]),
    ));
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
