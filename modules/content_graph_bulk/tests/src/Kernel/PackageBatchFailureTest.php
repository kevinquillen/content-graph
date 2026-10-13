<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_bulk\Kernel;

use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\content_graph_bulk\PackageBatch;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\AbstractLogger;

/**
 * Tests that a failed bulk build tells the operator nothing about the server.
 *
 * Builder errors name absolute filesystem paths, and the batch used to
 * put the raw message on screen. The operator now gets a generic error
 * and the detail goes to the site log.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class PackageBatchFailureTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * A builder error naming a path on the server.
   */
  private const DETAIL = 'Failed to finalize zip at /var/www/private/cg-promote/cg-package-1.zip.partial-ab';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'content_graph_bulk',
    'file',
    'system',
    'user',
    'views',
    'views_bulk_operations',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem(): void {
    parent::setUpFilesystem();
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
  }

  /**
   * The operator sees a generic error, and the log keeps the path.
   */
  public function testBuildFailureMessageHidesThePath(): void {
    $this->installEntitySchema('user');
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
    ]);
    $this->createUser();
    $this->setCurrentUser($this->createUser(['export content graph packages']));

    $builder = $this->createMock(ContentPackageBuilderInterface::class);
    $builder->method('build')->willThrowException(new \RuntimeException(self::DETAIL));
    $this->container->set('content_graph.package.builder', $builder);

    $logger = new class() extends AbstractLogger {

      /**
       * Every message logged, with its placeholders filled in.
       *
       * @var list<string>
       */
      public array $messages = [];

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        $this->messages[] = strtr((string) $message, array_filter($context, 'is_string'));
      }

    };
    $this->container->get('logger.channel.content_graph')->addLogger($logger);

    $context = ['results' => []];
    $this->container->get(PackageBatch::class)->build([['entity_type' => 'node', 'uuid' => 'any']], FALSE, $context);

    $this->assertSame('The package could not be built. The details have been logged.', $context['results']['error']);
    $this->assertNotEmpty(array_filter($logger->messages, static fn (string $message): bool => str_contains($message, self::DETAIL)), 'The site log keeps the path.');
  }

}
