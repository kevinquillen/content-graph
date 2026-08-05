<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_arangodb\Unit;

use ArangoDBClient\Connection;
use Drupal\content_graph_arangodb\ArangoDbClientFactory;
use Drupal\content_graph_arangodb\NullArangoDbClient;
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
   * Missing settings yield a null object, not NULL and not an exception.
   *
   * This deliberately reverses the original contract. Throwing here put
   * the failure at *container build*, because this is a factory service,
   * so enabling the module without settings broke every request and every
   * Drush command including ones that never touch ArangoDB. `drush
   * php:eval` could not run at all.
   *
   * Returning NULL was the first attempt and was worse: a Symfony service
   * cannot be NULL, and Drush's ReverseContainer walks constructor
   * arguments to map a command back to its service ID, so a NULL there
   * broke *every* Drush command on the site, including `pm:install`. The
   * null object keeps the container coherent.
   *
   * It deliberately does not implement the client interface, so nothing
   * can run a query against it and silently receive nothing. The intent
   * behind the original exception, that misconfiguration must not quietly
   * do nothing, is preserved a layer up: the sync service logs and the
   * Drush commands report.
   */
  public function testMissingSettingsYieldsNullObject(): void {
    $this->assertInstanceOf(NullArangoDbClient::class, ArangoDbClientFactory::fromSettings(new Settings([])));
  }

  /**
   * An empty endpoint is treated the same as absent settings.
   */
  public function testEmptyEndpointYieldsNullObject(): void {
    $this->assertInstanceOf(NullArangoDbClient::class, ArangoDbClientFactory::fromSettings(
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
