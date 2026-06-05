<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_canvas_scaffold\Unit;

use Drupal\content_graph_canvas_scaffold\CanvasSchemaValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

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

  /**
   * Regression: real Rich Text component scaffolded with `''` in
   * enum but no `''` in meta:enum. Canvas silently rejected the
   * component → fell out of library palette → CKE never appeared.
   * Validator should catch this before it ships.
   */
  public function testRejectsEnumValueMissingFromMetaEnum(): void {
    $errors = $this->validator->validate($this->sdcWithProp('spacing', [
      'type' => 'string',
      'enum' => ['', 'large', 'small'],
      'meta:enum' => ['large' => 'Large', 'small' => 'Small'],
    ]), 'sdc');
    $this->assertContainsString('enum values without matching meta:enum keys', $errors);
  }

  public function testAcceptsCompletelyAlignedEnumAndMetaEnum(): void {
    $errors = $this->validator->validate($this->sdcWithProp('spacing', [
      'type' => 'string',
      'enum' => ['large', 'small'],
      'meta:enum' => ['large' => 'Large', 'small' => 'Small'],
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

  // ------------------------------------------------------------
  // Permissive treatment of optional SDC metadata keys.
  //
  // The validator only checks what Canvas actually enforces.
  // SDC-level decoration like `group:`, `description:`,
  // `libraryOverrides:`, `replaces:`, and forward-compat `x-*`
  // keys are passed through silently — verified by these tests.
  // ------------------------------------------------------------

  public function testAcceptsGroupKey(): void {
    $errors = $this->validator->validate([
      '$schema' => 'X',
      'name' => 'X',
      'group' => 'Hero',
      'props' => ['type' => 'object', 'properties' => [], 'additionalProperties' => FALSE],
    ], 'sdc');
    $this->assertSame([], $errors);
  }

  public function testAcceptsDescriptionKey(): void {
    $errors = $this->validator->validate([
      '$schema' => 'X',
      'name' => 'X',
      'description' => 'A component for showing hero content.',
      'props' => ['type' => 'object', 'properties' => [], 'additionalProperties' => FALSE],
    ], 'sdc');
    $this->assertSame([], $errors);
  }

  public function testAcceptsLibraryOverridesKey(): void {
    $errors = $this->validator->validate([
      '$schema' => 'X',
      'name' => 'X',
      'libraryOverrides' => [
        'dependencies' => ['core/drupal'],
      ],
      'props' => ['type' => 'object', 'properties' => [], 'additionalProperties' => FALSE],
    ], 'sdc');
    $this->assertSame([], $errors);
  }

  public function testAcceptsReplacesKey(): void {
    $errors = $this->validator->validate([
      '$schema' => 'X',
      'name' => 'X',
      'replaces' => 'other_theme:hero',
      'props' => ['type' => 'object', 'properties' => [], 'additionalProperties' => FALSE],
    ], 'sdc');
    $this->assertSame([], $errors);
  }

  public function testAcceptsUnknownXPrefixedKeys(): void {
    // Forward-compat: Canvas may add new `x-*` keys; the validator
    // shouldn't reject ones it doesn't know.
    $errors = $this->validator->validate($this->sdcWithProp('field', [
      'type' => 'string',
      'x-future-canvas-hint' => 'something',
      'x-canvas-version' => '2.0',
    ]), 'sdc');
    $this->assertSame([], $errors);
  }

  public function testAcceptsPropLevelGroupAndDescription(): void {
    $errors = $this->validator->validate($this->sdcWithProp('heading', [
      'type' => 'string',
      'title' => 'Heading',
      'description' => 'The card heading.',
    ]), 'sdc');
    $this->assertSame([], $errors);
  }

  // ------------------------------------------------------------
  // Cross-validation against Canvas's own canvas_test_sdc corpus.
  //
  // Each fixture below is a real SDC component shipped with
  // Canvas's test module. If validating any of them produces
  // errors, our rules are stricter than Canvas's — either fix
  // the rule or document the deviation in the corpus README.
  // ------------------------------------------------------------

  /**
   * @return iterable<string, array{0: string}>
   */
  public static function canvasTestSdcFixtures(): iterable {
    $dir = __DIR__ . '/../../fixtures/canvas_sdc_reference';
    foreach (glob($dir . '/*.component.yml') ?: [] as $path) {
      yield basename($path) => [$path];
    }
  }

  #[DataProvider('canvasTestSdcFixtures')]
  public function testCanvasTestSdcFixturePassesValidation(string $path): void {
    /** @var array<string, mixed> $schema */
    $schema = Yaml::parseFile($path);
    $errors = $this->validator->validate($schema, 'sdc');
    $this->assertSame(
      [],
      $errors,
      sprintf(
        "Canvas's own SDC fixture `%s` should validate clean — if errors appear, our rules are stricter than Canvas itself.\nErrors:\n  - %s",
        basename($path),
        implode("\n  - ", $errors),
      ),
    );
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
