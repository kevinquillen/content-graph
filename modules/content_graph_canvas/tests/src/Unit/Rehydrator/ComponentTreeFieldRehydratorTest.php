<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_canvas\Unit\Rehydrator;

use Drupal\content_graph\Import\EntityMatcherInterface;
use Drupal\content_graph_canvas\Rehydrator\ComponentTreeFieldRehydrator;
use Drupal\content_graph_canvas\Schema\CanvasComponentSchemaReaderInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the component_tree field rehydrator.
 *
 * The rehydrator's job: take each component_tree item's inputs JSON
 * (with target_uuid-shaped references), translate each reference back
 * to its target_id on the local site via the matcher, return the
 * field values with rewritten inputs.
 *
 * Tests cover happy path, multi-item entity_reference props, missing
 * Component config (schema reader returns empty), unresolvable
 * target_uuid (reference dropped + warning), non-reference props
 * unchanged, malformed inputs JSON gracefully degraded.
 */
#[Group('content_graph_canvas')]
final class ComponentTreeFieldRehydratorTest extends TestCase {

  /**
   * Resolves packaged UUIDs to local entities.
   */
  private EntityMatcherInterface $matcher;

  /**
   * Reports which component input props are entity references.
   */
  private CanvasComponentSchemaReaderInterface $schemaReader;

  /**
   * Supplies the logger channel used during rehydration.
   */
  private LoggerChannelFactoryInterface $loggerFactory;

  /**
   * The rehydrator under test.
   */
  private ComponentTreeFieldRehydrator $rehydrator;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->matcher = $this->createMock(EntityMatcherInterface::class);
    $this->schemaReader = $this->createMock(CanvasComponentSchemaReaderInterface::class);
    $logger = $this->createMock(LoggerChannelInterface::class);
    $this->loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $this->loggerFactory->method('get')->willReturn($logger);
    $this->rehydrator = new ComponentTreeFieldRehydrator(
      $this->matcher,
      $this->schemaReader,
      $this->loggerFactory,
    );
  }

  /**
   * Supports only the component_tree field type.
   */
  public function testSupportsOnlyComponentTreeFieldType(): void {
    $this->assertTrue($this->rehydrator->supportsFieldType('component_tree'));
    $this->assertFalse($this->rehydrator->supportsFieldType('entity_reference'));
    $this->assertFalse($this->rehydrator->supportsFieldType('entity_reference_revisions'));
  }

  /**
   * Happy path: single media reference translated UUID → target_id.
   */
  public function testRewritesSingleReferenceUuidToLocalId(): void {
    $this->schemaReader->method('entityReferenceProps')
      ->with('sdc.haven_theme.hero-side-by-side')
      ->willReturn(['media' => ['target_type' => 'media', 'multi_value' => FALSE]]);

    $resolved = $this->createMock(EntityInterface::class);
    $resolved->method('id')->willReturn(42);
    $this->matcher->method('match')
      ->with('media', 'abc-uuid')
      ->willReturn($resolved);

    $packaged = [
      [
        'component_id' => 'sdc.haven_theme.hero-side-by-side',
        'inputs' => json_encode([
          'heading_text' => 'Hello world',
          'media' => ['target_uuid' => 'abc-uuid', 'target_entity_type' => 'media'],
          'background' => 'primary',
        ]),
      ],
    ];

    $result = $this->rehydrator->rehydrate('components', $packaged);

    $this->assertSame([], $result['warnings']);
    $resultInputs = json_decode($result['values'][0]['inputs'], TRUE);
    $this->assertSame(['target_id' => '42'], $resultInputs['media']);
    $this->assertSame('Hello world', $resultInputs['heading_text']);
    $this->assertSame('primary', $resultInputs['background']);
  }

  /**
   * Multi-value reference props translate each item independently.
   */
  public function testRewritesMultiValueReference(): void {
    $this->schemaReader->method('entityReferenceProps')
      ->with('sdc.haven_theme.card-grid')
      ->willReturn(['related_articles' => ['target_type' => 'node', 'multi_value' => TRUE]]);

    $node1 = $this->createMock(EntityInterface::class);
    $node1->method('id')->willReturn(100);
    $node2 = $this->createMock(EntityInterface::class);
    $node2->method('id')->willReturn(200);
    $this->matcher->method('match')
      ->willReturnCallback(static fn (string $type, string $uuid) => match ($uuid) {
        'uuid-a' => $node1,
        'uuid-b' => $node2,
        default => NULL,
      });

    $packaged = [
      [
        'component_id' => 'sdc.haven_theme.card-grid',
        'inputs' => json_encode([
          'related_articles' => [
            ['target_uuid' => 'uuid-a', 'target_entity_type' => 'node'],
            ['target_uuid' => 'uuid-b', 'target_entity_type' => 'node'],
          ],
        ]),
      ],
    ];

    $result = $this->rehydrator->rehydrate('components', $packaged);
    $inputs = json_decode($result['values'][0]['inputs'], TRUE);
    $this->assertSame([
      ['target_id' => '100'],
      ['target_id' => '200'],
    ], $inputs['related_articles']);
  }

  /**
   * Component config missing on target → inputs pass through unchanged.
   *
   * Schema reader returns empty when the Component config isn't
   * deployed on target. We don't try to guess which inputs are
   * references; we pass them through. Component won't render
   * correctly (config-drift issue), but the apply itself succeeds.
   */
  public function testMissingComponentSchemaPassesInputsUnchanged(): void {
    $this->schemaReader->method('entityReferenceProps')
      ->willReturn([]);

    $packaged = [
      [
        'component_id' => 'sdc.unknown.component',
        'inputs' => json_encode([
          'media' => ['target_uuid' => 'abc-uuid', 'target_entity_type' => 'media'],
        ]),
      ],
    ];

    $result = $this->rehydrator->rehydrate('components', $packaged);
    $inputs = json_decode($result['values'][0]['inputs'], TRUE);
    // target_uuid still there because we didn't know to translate it.
    $this->assertArrayHasKey('target_uuid', $inputs['media']);
  }

  /**
   * Unresolvable target_uuid on target → reference dropped, warning logged.
   */
  public function testUnresolvableUuidDropsReferenceWithWarning(): void {
    $this->schemaReader->method('entityReferenceProps')
      ->willReturn(['media' => ['target_type' => 'media', 'multi_value' => FALSE]]);
    $this->matcher->method('match')->willReturn(NULL);

    $packaged = [
      [
        'component_id' => 'sdc.haven_theme.hero',
        'inputs' => json_encode([
          'media' => ['target_uuid' => 'ghost-uuid', 'target_entity_type' => 'media'],
          'heading_text' => 'Survived',
        ]),
      ],
    ];

    $result = $this->rehydrator->rehydrate('components', $packaged);
    $this->assertNotEmpty($result['warnings']);
    $this->assertStringContainsString('ghost-uuid', $result['warnings'][0]);

    $inputs = json_decode($result['values'][0]['inputs'], TRUE);
    // target_uuid stripped from the media prop; heading untouched.
    $this->assertArrayNotHasKey('target_uuid', $inputs['media']);
    $this->assertArrayNotHasKey('target_id', $inputs['media']);
    $this->assertSame('Survived', $inputs['heading_text']);
  }

  /**
   * Leaves non-reference props untouched when other props are references.
   */
  public function testNonReferencePropsAreLeftAlone(): void {
    $this->schemaReader->method('entityReferenceProps')
      ->willReturn(['media' => ['target_type' => 'media', 'multi_value' => FALSE]]);
    $resolved = $this->createMock(EntityInterface::class);
    $resolved->method('id')->willReturn(42);
    $this->matcher->method('match')->willReturn($resolved);

    $textValue = ['value' => '<p>Hello <strong>world</strong></p>', 'format' => 'canvas_html_block'];
    $packaged = [
      [
        'component_id' => 'sdc.haven_theme.hero',
        'inputs' => json_encode([
          'media' => ['target_uuid' => 'abc-uuid'],
          'text' => $textValue,
          'level' => 2,
          'align' => 'center',
        ]),
      ],
    ];

    $result = $this->rehydrator->rehydrate('components', $packaged);
    $inputs = json_decode($result['values'][0]['inputs'], TRUE);
    $this->assertSame($textValue, $inputs['text']);
    $this->assertSame(2, $inputs['level']);
    $this->assertSame('center', $inputs['align']);
  }

  /**
   * Passes an item with malformed inputs JSON through with a warning.
   */
  public function testMalformedInputsJsonWarnsAndPasses(): void {
    $this->schemaReader->method('entityReferenceProps')->willReturn([]);
    $packaged = [
      [
        'component_id' => 'sdc.haven_theme.heading',
        'inputs' => '{NOT VALID JSON',
      ],
    ];

    $result = $this->rehydrator->rehydrate('components', $packaged);
    $this->assertNotEmpty($result['warnings']);
    $this->assertStringContainsString('inputs JSON could not be decoded', $result['warnings'][0]);
    // Item still in values (passed through unchanged).
    $this->assertSame('{NOT VALID JSON', $result['values'][0]['inputs']);
  }

  /**
   * Passes items that carry empty inputs through without crashing.
   */
  public function testEmptyInputsItemsPassThroughCleanly(): void {
    $packaged = [
      ['component_id' => 'sdc.haven_theme.section', 'inputs' => ''],
      ['component_id' => 'sdc.haven_theme.spacer', 'inputs' => NULL],
    ];

    $result = $this->rehydrator->rehydrate('components', $packaged);
    $this->assertSame([], $result['warnings']);
    $this->assertCount(2, $result['values']);
  }

}
