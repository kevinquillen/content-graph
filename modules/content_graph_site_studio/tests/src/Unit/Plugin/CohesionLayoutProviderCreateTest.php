<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_site_studio\Unit\Plugin;

use Drupal\content_graph_site_studio\Plugin\ContentGraphProvider\CohesionLayoutProvider;
use Drupal\content_graph\Field\FieldTypeClassifier;
use Drupal\content_graph_site_studio\Json\CohesionJsonReferenceWalker;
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
#[Group('content_graph_site_studio')]
final class CohesionLayoutProviderCreateTest extends UnitTestCase {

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
    $container->set('content_graph_site_studio.json_reference_walker', new CohesionJsonReferenceWalker());
    $container->set('logger.channel.content_graph_site_studio', $this->createMock(LoggerChannelInterface::class));

    $provider = CohesionLayoutProvider::create($container, [], 'cohesion_layout', []);

    $this->assertInstanceOf(CohesionLayoutProvider::class, $provider);
    $properties = [
      'referenceWalker',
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
