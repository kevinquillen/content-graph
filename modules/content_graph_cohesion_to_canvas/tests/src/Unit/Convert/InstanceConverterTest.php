<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_cohesion_to_canvas\Unit\Convert;

use Drupal\content_graph_cohesion_to_canvas\Convert\InstanceConverter;
use Drupal\content_graph_cohesion_to_canvas\Convert\ReferenceValueTranslator;
use Drupal\content_graph_cohesion_to_canvas\Mapping\CohesionToCanvasMappingInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Drupal\content_graph_cohesion_to_canvas\Convert\InstanceConverter
 */
#[Group('content_graph_cohesion_to_canvas')]
final class InstanceConverterTest extends TestCase {

  private const HEADING_UUID = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
  private const BODY_UUID = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
  private const MEDIA_UUID = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
  private const REFERENCED_MEDIA = '11111111-1111-4111-8111-111111111111';

  private InstanceConverter $converter;

  protected function setUp(): void {
    parent::setUp();
    $this->converter = new InstanceConverter(new ReferenceValueTranslator());
  }

  /**
   * Happy path — every source field has a mapping, no defaults
   * needed.
   */
  public function testMappedFieldsBecomeCanvasInputs(): void {
    $result = $this->converter->convert(
      model: [
        self::HEADING_UUID => 'Welcome',
        self::BODY_UUID => 'Hello world',
      ],
      mapping: $this->mappingWith([
        self::HEADING_UUID => 'heading',
        self::BODY_UUID => 'body',
      ]),
    );
    $this->assertSame(['heading' => 'Welcome', 'body' => 'Hello world'], $result->inputs);
    $this->assertTrue($result->isClean());
  }

  /**
   * Source fields without mappings are dropped and recorded.
   */
  public function testUnmappedFieldsAreDroppedWithReason(): void {
    $result = $this->converter->convert(
      model: [
        self::HEADING_UUID => 'Welcome',
        self::BODY_UUID => 'Hello',
      ],
      mapping: $this->mappingWith([
        self::HEADING_UUID => 'heading',
        // body intentionally missing
      ]),
    );
    $this->assertSame(['heading' => 'Welcome'], $result->inputs);
    $this->assertSame([self::BODY_UUID => 'no_mapping'], $result->droppedFields);
    $this->assertFalse($result->isClean());
  }

  /**
   * Bracket-form reference values flow through the translator.
   */
  public function testReferenceValuesAreTranslated(): void {
    $result = $this->converter->convert(
      model: [
        self::MEDIA_UUID => '[media-reference:media:' . self::REFERENCED_MEDIA . ']',
      ],
      mapping: $this->mappingWith([
        self::MEDIA_UUID => 'media',
      ]),
    );
    $this->assertSame(
      ['target_uuid' => self::REFERENCED_MEDIA, 'target_entity_type' => 'media'],
      $result->inputs['media'],
    );
  }

  /**
   * Prop defaults fill in for Canvas props the source doesn't supply.
   */
  public function testPropDefaultsApplyForUnsetProps(): void {
    $result = $this->converter->convert(
      model: [
        self::HEADING_UUID => 'Welcome',
      ],
      mapping: $this->mappingWith(
        fields: [self::HEADING_UUID => 'heading'],
        defaults: ['variant' => 'default', 'size' => 'lg'],
      ),
    );
    $this->assertSame('Welcome', $result->inputs['heading']);
    $this->assertSame('default', $result->inputs['variant']);
    $this->assertSame('lg', $result->inputs['size']);
    $this->assertSame(['variant', 'size'], $result->defaultsApplied);
  }

  /**
   * Source values win over defaults — defaults only fill when source
   * has nothing for that prop.
   */
  public function testSourceValuesOverrideDefaults(): void {
    $result = $this->converter->convert(
      model: [
        self::HEADING_UUID => 'Custom',
      ],
      mapping: $this->mappingWith(
        fields: [self::HEADING_UUID => 'heading'],
        defaults: ['heading' => 'Default heading'],
      ),
    );
    $this->assertSame('Custom', $result->inputs['heading']);
    $this->assertSame([], $result->defaultsApplied);
  }

  /**
   * Translator warnings (e.g. link-form deferral) bubble up to the
   * conversion result, prefixed with the prop name.
   */
  public function testTranslatorWarningsBubble(): void {
    $result = $this->converter->convert(
      model: [
        self::MEDIA_UUID => ['href' => 'internal:/node/123', 'title' => 'X'],
      ],
      mapping: $this->mappingWith([
        self::MEDIA_UUID => 'media',
      ]),
    );
    $this->assertCount(1, $result->warnings);
    $this->assertStringContainsString('media:', $result->warnings[0]);
    $this->assertStringContainsString('link-form', $result->warnings[0]);
  }

  /**
   * Empty source model + no defaults = empty inputs, still clean.
   */
  public function testEmptyModelProducesEmptyInputs(): void {
    $result = $this->converter->convert(
      model: [],
      mapping: $this->mappingWith([]),
    );
    $this->assertSame([], $result->inputs);
    $this->assertTrue($result->isClean());
  }

  /**
   * Empty source + defaults = inputs from defaults only.
   */
  public function testEmptyModelWithDefaultsProducesDefaultedInputs(): void {
    $result = $this->converter->convert(
      model: [],
      mapping: $this->mappingWith(
        fields: [],
        defaults: ['variant' => 'default'],
      ),
    );
    $this->assertSame(['variant' => 'default'], $result->inputs);
    $this->assertSame(['variant'], $result->defaultsApplied);
  }

  /**
   * @param array<string, string> $fields
   * @param array<string, mixed> $defaults
   */
  private function mappingWith(array $fields, array $defaults = []): CohesionToCanvasMappingInterface {
    $m = $this->createMock(CohesionToCanvasMappingInterface::class);
    $m->method('getFieldMapping')->willReturn($fields);
    $m->method('getPropDefaults')->willReturn($defaults);
    $m->method('getSlotMapping')->willReturn([]);
    return $m;
  }

}
