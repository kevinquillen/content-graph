<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_canvas_scaffold\Unit;

use Drupal\content_graph_canvas_scaffold\CanvasSchemaValidator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Validator that codifies Canvas's known schema acceptance rules.
 *
 * Each known failure mode (every real-site import error the user
 * has reported) has a dedicated test here. New failure modes get
 * a new test alongside the fix that handles them.
 *
 * @covers \Drupal\content_graph_canvas_scaffold\CanvasSchemaValidator
 */
#[Group('content_graph_canvas_scaffold')]
final class CanvasSchemaValidatorTest extends TestCase {

  private CanvasSchemaValidator $validator;

  protected function setUp(): void {
    parent::setUp();
    $this->validator = new CanvasSchemaValidator();
  }

  // ------------------------------------------------------------
  // SDC structural rules.
  // ------------------------------------------------------------

  public function testSdcRequiresSchemaUrl(): void {
    $errors = $this->validator->validate([
      'name' => 'Hero',
      'props' => ['type' => 'object', 'properties' => [], 'additionalProperties' => FALSE],
    ], 'sdc');
    $this->assertContainsString('$schema', $errors);
  }

  public function testSdcRequiresName(): void {
    $errors = $this->validator->validate([
      '$schema' => 'https://example.com/schema',
      'props' => ['type' => 'object', 'properties' => [], 'additionalProperties' => FALSE],
    ], 'sdc');
    $this->assertContainsString('name', $errors);
  }

  public function testSdcEmptyPropsMustHaveAdditionalPropertiesFalse(): void {
    $errors = $this->validator->validate([
      '$schema' => 'X',
      'name' => 'X',
      'props' => ['type' => 'object', 'properties' => []],
    ], 'sdc');
    $this->assertContainsString('additionalProperties: false', $errors);
  }

  public function testSdcMinimalValidComponentPasses(): void {
    $errors = $this->validator->validate([
      '$schema' => 'X',
      'name' => 'X',
      'props' => ['type' => 'object', 'properties' => [], 'additionalProperties' => FALSE],
    ], 'sdc');
    $this->assertSame([], $errors);
  }

  // ------------------------------------------------------------
  // Code Component structural rules.
  // ------------------------------------------------------------

  public function testCodeComponentRequiresMachineName(): void {
    $errors = $this->validator->validate(['name' => 'X', 'props' => []], 'code');
    $this->assertContainsString('machineName', $errors);
  }

  public function testCodeComponentMinimalValidPasses(): void {
    $errors = $this->validator->validate([
      'machineName' => 'hero',
      'name' => 'Hero',
      'props' => [],
    ], 'code');
    $this->assertSame([], $errors);
  }

  // ------------------------------------------------------------
  // Per-prop rules.
  // ------------------------------------------------------------

  public function testRejectsPerPropRequiredKey(): void {
    $errors = $this->validator->validate($this->sdcWithProp('heading', [
      'type' => 'string',
      'required' => TRUE,
    ]), 'sdc');
    $this->assertContainsString('per-prop `required`', $errors);
  }

  public function testRejectsRequiresReviewAnnotation(): void {
    $errors = $this->validator->validate($this->sdcWithProp('heading', [
      'type' => 'string',
      '#requires_review' => 'something',
    ]), 'sdc');
    $this->assertContainsString('#requires_review', $errors);
  }

  public function testRejectsWysiwygAnnotation(): void {
    $errors = $this->validator->validate($this->sdcWithProp('body', [
      'type' => 'string',
      '#wysiwyg' => TRUE,
    ]), 'sdc');
    $this->assertContainsString('#wysiwyg', $errors);
  }

  /**
   * Regression: the actual bug user reported.
   * `format: color` is NOT in JsonSchemaStringFormat — Canvas
   * throws ValueError on import.
   */
  public function testRejectsFormatColor(): void {
    $errors = $this->validator->validate($this->sdcWithProp('brand', [
      'type' => 'string',
      'format' => 'color',
    ]), 'sdc');
    $this->assertContainsString('format: color', $errors);
  }

  public function testAcceptsStandardJsonSchemaFormats(): void {
    foreach (CanvasSchemaValidator::ALLOWED_FORMATS as $format) {
      $errors = $this->validator->validate($this->sdcWithProp('p', [
        'type' => 'string', 'format' => $format,
      ]), 'sdc');
      $this->assertSame([], $errors, "Format `$format` should validate");
    }
  }

  public function testRejectsUnknownFormattingContext(): void {
    $errors = $this->validator->validate($this->sdcWithProp('body', [
      'type' => 'string',
      'x-formatting-context' => 'unknown',
    ]), 'sdc');
    $this->assertContainsString('x-formatting-context', $errors);
  }

  public function testAcceptsBlockAndInlineFormattingContext(): void {
    foreach (['block', 'inline'] as $context) {
      $errors = $this->validator->validate($this->sdcWithProp('p', [
        'type' => 'string',
        'contentMediaType' => 'text/html',
        'x-formatting-context' => $context,
      ]), 'sdc');
      $this->assertSame([], $errors);
    }
  }

  public function testRejectsUnknownContentMediaType(): void {
    $errors = $this->validator->validate($this->sdcWithProp('body', [
      'type' => 'string',
      'contentMediaType' => 'application/weirdo',
    ]), 'sdc');
    $this->assertContainsString('contentMediaType', $errors);
  }

  public function testAcceptsCanvasRefs(): void {
    foreach (['image', 'content-entity-reference', 'video'] as $refName) {
      $errors = $this->validator->validate($this->sdcWithProp('p', [
        'type' => 'object',
        '$ref' => "json-schema-definitions://canvas.module/$refName",
      ]), 'sdc');
      $this->assertSame([], $errors);
    }
  }

  public function testRejectsNonCanvasRef(): void {
    $errors = $this->validator->validate($this->sdcWithProp('p', [
      'type' => 'object',
      '$ref' => 'https://example.com/random/schema',
    ]), 'sdc');
    $this->assertContainsString('$ref', $errors);
  }

  // ------------------------------------------------------------
  // meta:enum key rules — the dot/2rem/SVG family.
  // ------------------------------------------------------------

  public function testRejectsDotInMetaEnumKey(): void {
    $errors = $this->validator->validate($this->sdcWithProp('size', [
      'type' => 'string',
      'enum' => ['1.5'],
      'meta:enum' => ['1.5' => '1.5x'],
    ]), 'sdc');
    $this->assertContainsString('meta:enum key `1.5`', $errors);
  }

  public function testRejectsLeadingDigitWithLetterInMetaEnumKey(): void {
    $errors = $this->validator->validate($this->sdcWithProp('spacing', [
      'type' => 'string',
      'enum' => ['2rem'],
      'meta:enum' => ['2rem' => '2 rem'],
    ]), 'sdc');
    $this->assertContainsString('meta:enum key `2rem`', $errors);
  }

  public function testAcceptsNumericWithSeparatorMetaEnumKeys(): void {
    $errors = $this->validator->validate($this->sdcWithProp('ratio', [
      'type' => 'string',
      'enum' => ['2:1', '16:9', '1:1'],
      'meta:enum' => ['2:1' => '2×1', '16:9' => '16×9', '1:1' => 'Square'],
    ]), 'sdc');
    $this->assertSame([], $errors);
  }

  public function testAcceptsIdentifierStyleMetaEnumKeys(): void {
    $errors = $this->validator->validate($this->sdcWithProp('size', [
      'type' => 'string',
      'enum' => ['default', 'large', 'text-xl', 'coh_image_responsive'],
      'meta:enum' => [
        'default' => 'Default',
        'large' => 'Large',
        'text-xl' => 'XL',
        'coh_image_responsive' => 'Responsive',
      ],
    ]), 'sdc');
    $this->assertSame([], $errors);
  }

  // ------------------------------------------------------------
  // Required-props-need-examples rule.
  // ------------------------------------------------------------

  public function testRejectsRequiredPropWithoutExamples(): void {
    $errors = $this->validator->validate([
      '$schema' => 'X',
      'name' => 'X',
      'props' => [
        'type' => 'object',
        'required' => ['heading'],
        'properties' => [
          'heading' => ['type' => 'string', 'title' => 'Heading'],
        ],
      ],
    ], 'sdc');
    $this->assertContainsString('must have non-empty `examples`', $errors);
  }

  public function testAcceptsRequiredPropWithExamples(): void {
    $errors = $this->validator->validate([
      '$schema' => 'X',
      'name' => 'X',
      'props' => [
        'type' => 'object',
        'required' => ['heading'],
        'properties' => [
          'heading' => ['type' => 'string', 'title' => 'Heading', 'examples' => ['Example']],
        ],
      ],
    ], 'sdc');
    $this->assertSame([], $errors);
  }

  // ------------------------------------------------------------
  // URL example rules.
  // ------------------------------------------------------------

  public function testRejectsHashUrlExample(): void {
    $errors = $this->validator->validate($this->sdcWithProp('link', [
      'type' => 'string',
      'format' => 'uri-reference',
      'examples' => ['#'],
    ]), 'sdc');
    $this->assertContainsString('`#`', $errors);
  }

  public function testAcceptsValidUrlExample(): void {
    $errors = $this->validator->validate($this->sdcWithProp('link', [
      'type' => 'string',
      'format' => 'uri-reference',
      'examples' => ['/'],
    ]), 'sdc');
    $this->assertSame([], $errors);
  }

  /**
   * @param array<string, mixed> $propSchema
   *
   * @return array<string, mixed>
   */
  private function sdcWithProp(string $name, array $propSchema): array {
    return [
      '$schema' => 'https://example.com/schema',
      'name' => 'Test',
      'props' => [
        'type' => 'object',
        'properties' => [$name => $propSchema],
      ],
    ];
  }

  /**
   * @param list<string> $errors
   */
  private function assertContainsString(string $needle, array $errors): void {
    foreach ($errors as $error) {
      if (str_contains($error, $needle)) {
        $this->assertTrue(TRUE, "Found `$needle` in: $error");
        return;
      }
    }
    $this->fail("Expected error containing `$needle`, got:\n" . implode("\n", $errors));
  }

}
