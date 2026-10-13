<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_canvas\Unit\Plugin;

use Drupal\content_graph_canvas\Plugin\ContentGraphProvider\CanvasPageProvider;
use Drupal\content_graph\Field\FieldTypeClassifier;
use Drupal\content_graph_canvas\Schema\CanvasComponentSchemaReaderInterface;
use Drupal\content_graph\Package\ContentEntitySerializerInterface;
use Drupal\content_graph\Text\RichTextEmbedWalkerInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldTypePluginManagerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Path\PathValidatorInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that create() builds the provider with every service it needs.
 *
 * The provider keeps the base provider's constructor and takes its own
 * services in create(), so a service it forgets to set would only fail
 * the first time it is used, deep inside an index or a package build.
 */
#[Group('content_graph_canvas')]
final class CanvasPageProviderCreateTest extends UnitTestCase {

  /**
   * Every property the provider reads is set, its own and the base's.
   */
  public function testCreateSetsEveryService(): void {
    $container = new ContainerBuilder();
    $container->set('entity_type.manager', $this->createMock(EntityTypeManagerInterface::class));
    $container->set(ContentEntitySerializerInterface::class, $this->createMock(ContentEntitySerializerInterface::class));
    $container->set(RichTextEmbedWalkerInterface::class, $this->createMock(RichTextEmbedWalkerInterface::class));
    $container->set(FieldTypeClassifier::class, new FieldTypeClassifier($this->createMock(FieldTypePluginManagerInterface::class)));
    $container->set('path.validator', $this->createMock(PathValidatorInterface::class));
    $container->set('content_graph_canvas.component_schema_reader', $this->createMock(CanvasComponentSchemaReaderInterface::class));
    $container->set('logger.channel.content_graph_canvas', $this->createMock(LoggerChannelInterface::class));

    $provider = CanvasPageProvider::create($container, [], 'canvas_page', []);

    $this->assertInstanceOf(CanvasPageProvider::class, $provider);
    $properties = [
      'schemaReader',
      'logger',
      'entityTypeManager',
      'packageSerializer',
      'richTextEmbedWalker',
      'fieldTypeClassifier',
      'pathValidator',
    ];
    foreach ($properties as $property) {
      $this->assertTrue((new \ReflectionProperty($provider, $property))->isInitialized($provider), $property . ' is set.');
    }
  }

}
