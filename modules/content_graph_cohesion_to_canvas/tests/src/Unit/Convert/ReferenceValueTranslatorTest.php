<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_cohesion_to_canvas\Unit\Convert;

use Drupal\content_graph_cohesion_to_canvas\Convert\ReferenceValueTranslator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Drupal\content_graph_cohesion_to_canvas\Convert\ReferenceValueTranslator
 */
#[Group('content_graph_cohesion_to_canvas')]
final class ReferenceValueTranslatorTest extends TestCase {

  private const MEDIA_UUID = '11111111-1111-4111-8111-111111111111';
  private const FILE_UUID = '22222222-2222-4222-8222-222222222222';

  private ReferenceValueTranslator $translator;

  protected function setUp(): void {
    parent::setUp();
    $this->translator = new ReferenceValueTranslator();
  }

  /**
   * Bracket-form token → Canvas reference shape.
   */
  public function testBracketFormTranslatesToCanvasShape(): void {
    $result = $this->translator->translate('[media-reference:media:' . self::MEDIA_UUID . ']');
    $this->assertSame(
      ['target_uuid' => self::MEDIA_UUID, 'target_entity_type' => 'media'],
      $result->value,
    );
    $this->assertSame([], $result->warnings);
  }

  /**
   * Bracket-form for file references — same shape, different entity_type.
   */
  public function testBracketFormFileReference(): void {
    $result = $this->translator->translate('[file-reference:file:' . self::FILE_UUID . ']');
    $this->assertSame('file', $result->value['target_entity_type']);
    $this->assertSame(self::FILE_UUID, $result->value['target_uuid']);
  }

  /**
   * UUID gets lowercased for consistency with the rest of the
   * graph projection's identity contract.
   */
  public function testUuidIsLowercased(): void {
    $upper = strtoupper(self::MEDIA_UUID);
    $result = $this->translator->translate('[media-reference:media:' . $upper . ']');
    $this->assertSame(self::MEDIA_UUID, $result->value['target_uuid']);
  }

  /**
   * Paired-key array → reshape to Canvas shape.
   */
  public function testPairedKeyShapeIsReshaped(): void {
    $result = $this->translator->translate([
      'entity_type' => 'node',
      'uuid' => self::MEDIA_UUID,
      'extra' => 'ignored',
    ]);
    $this->assertSame(
      ['target_uuid' => self::MEDIA_UUID, 'target_entity_type' => 'node'],
      $result->value,
    );
  }

  /**
   * Multi-value (list of references) → list of Canvas shapes.
   */
  public function testMultiValueListIsTranslatedItemByItem(): void {
    $result = $this->translator->translate([
      '[media-reference:media:' . self::MEDIA_UUID . ']',
      ['entity_type' => 'node', 'uuid' => self::FILE_UUID],
    ]);
    $this->assertIsArray($result->value);
    $this->assertCount(2, $result->value);
    $this->assertSame('media', $result->value[0]['target_entity_type']);
    $this->assertSame('node', $result->value[1]['target_entity_type']);
  }

  /**
   * Internal-path link form is left unresolved with a warning.
   * Deferred to Phase 3+ converter context.
   */
  public function testInternalLinkFormIsDeferredWithWarning(): void {
    $value = ['href' => 'internal:/node/123', 'title' => 'X'];
    $result = $this->translator->translate($value);
    $this->assertSame($value, $result->value);
    $this->assertCount(1, $result->warnings);
    $this->assertStringContainsString('link-form', $result->warnings[0]);
  }

  /**
   * Non-reference scalars pass through unchanged.
   */
  public function testScalarsPassThrough(): void {
    foreach (['hello world', 42, 3.14, TRUE, FALSE, NULL] as $scalar) {
      $result = $this->translator->translate($scalar);
      $this->assertSame($scalar, $result->value);
      $this->assertSame([], $result->warnings);
    }
  }

  /**
   * Plain strings without bracket tokens pass through, even if they
   * contain other special characters. The bracket regex must not
   * over-match.
   */
  public function testPlainStringsAreNotMisinterpretedAsReferences(): void {
    foreach (['Just text', '[not:a:ref]', '<p>Markup</p>', 'media:something'] as $s) {
      $result = $this->translator->translate($s);
      $this->assertSame($s, $result->value);
    }
  }

  /**
   * Empty list returns empty list, not a warning.
   */
  public function testEmptyListReturnsEmptyList(): void {
    $result = $this->translator->translate([]);
    // Empty array hits the list-detection path (array_is_list([]) is TRUE).
    $this->assertSame([], $result->value);
  }

  /**
   * Associative arrays that aren't paired-key shape pass through.
   */
  public function testAssocArrayWithoutPairedKeysPassesThrough(): void {
    $value = ['heading' => 'Hi', 'level' => 2];
    $result = $this->translator->translate($value);
    $this->assertSame($value, $result->value);
  }

}
