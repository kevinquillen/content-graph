<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Access;

use Drupal\content_graph\Controller\ContentGraphEntityPreviewController;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\AbstractLogger;

/**
 * Tests that the entity panel keeps exception details out of its response.
 *
 * The panel answered a load failure with the exception's message in a
 * `detail` key. Storage exceptions carry SQL, table names and file paths,
 * which belong in the log for an operator rather than in a response any
 * `view content graph` holder can trigger.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class PreviewErrorDisclosureTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * A message shaped like what a storage failure really reports.
   */
  private const INTERNAL_DETAIL = 'SQLSTATE[42S02]: Base table or view not found: 1146 Table \'secret_db.node_field_data\' doesn\'t exist in /var/www/private/StorageBackend.php';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'node',
    'system',
    'user',
  ];

  /**
   * A load failure is logged in full and answered generically.
   */
  public function testLoadFailureDetailGoesToTheLogOnly(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('content_graph', ['content_graph_entity', 'content_graph_edge']);
    $this->createUser();
    $this->setCurrentUser($this->createUser(['access content', 'view content graph']));

    $logger = new class() extends AbstractLogger {

      /**
       * Messages logged so far, with placeholders substituted.
       *
       * @var list<string>
       */
      public array $messages = [];

      /**
       * {@inheritdoc}
       */
      public function log($level, \Stringable|string $message, array $context = []): void {
        $this->messages[] = strtr((string) $message, array_map('strval', array_filter($context, 'is_scalar')));
      }

    };
    $this->container->get('logger.factory')->addLogger($logger);

    $repository = $this->createMock(EntityRepositoryInterface::class);
    $repository->method('loadEntityByUuid')->willThrowException(new \RuntimeException(self::INTERNAL_DETAIL));
    $controller = new ContentGraphEntityPreviewController(
      $this->container->get('content_graph.live_indexer'),
      $this->container->get('content_graph.traversal'),
      $this->container->get('content_graph.database'),
      $this->container->get('content_graph.normalizer'),
      $this->container->get('content_graph.sensitive_field_redactor'),
      $this->container->get('content_graph.layout_position_cache'),
      $repository,
      $this->container->get('content_graph.access_wrapper'),
    );
    $controller->setStringTranslation($this->container->get('string_translation'));

    $response = $controller->entityJson('node', 'a0000000-0000-4000-8000-000000000001');

    $this->assertSame(500, $response->getStatusCode());
    $this->assertSame('Failed to load entity.', json_decode((string) $response->getContent(), TRUE)['error']);
    $this->assertStringNotContainsString('SQLSTATE', (string) $response->getContent());
    $this->assertStringNotContainsString('secret_db', (string) $response->getContent());
    $this->assertNotEmpty(
      array_filter($logger->messages, fn (string $message): bool => str_contains($message, 'secret_db.node_field_data')),
      'The full exception must still reach the log.',
    );
  }

}
