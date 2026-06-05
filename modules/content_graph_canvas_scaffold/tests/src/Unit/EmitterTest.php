<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_canvas_scaffold\Unit;

use Drupal\content_graph_canvas_scaffold\CanvasSchemaValidator;
use Drupal\content_graph_canvas_scaffold\CodeComponentScaffoldEmitter;
use Drupal\content_graph_canvas_scaffold\NormalizedComponent;
use Drupal\content_graph_canvas_scaffold\NormalizedField;
use Drupal\content_graph_canvas_scaffold\NormalizedSlot;
use Drupal\content_graph_canvas_scaffold\PropTranslator;
use Drupal\content_graph_canvas_scaffold\SdcScaffoldEmitter;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * @covers \Drupal\content_graph_canvas_scaffold\SdcScaffoldEmitter
 * @covers \Drupal\content_graph_canvas_scaffold\CodeComponentScaffoldEmitter
 */
#[Group('content_graph_canvas_scaffold')]
final class EmitterTest extends TestCase {

  private string $outputDir;

  protected function setUp(): void {
    parent::setUp();
    $this->outputDir = sys_get_temp_dir() . '/cgcs-test-' . uniqid('', TRUE);
    mkdir($this->outputDir, 0775, TRUE);
  }

  protected function tearDown(): void {
    parent::tearDown();
    $this->rrmdir($this->outputDir);
  }

  public function testSdcEmitterReturnsResultWithWrittenFiles(): void {
    $component = $this->sampleComponent('hero', 'Hero', [
      ['form-input', 'heading', 'Heading', FALSE],
      ['form-wysiwyg', 'body', 'Body', FALSE],
    ], [['cta-uuid', 'cta', 'CTA']]);

    $result = (new SdcScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);

    $this->assertContains('components/hero/hero.component.yml', $result->filesWritten);
    $this->assertContains('components/hero/hero.twig', $result->filesWritten);
    $this->assertFileExists($this->outputDir . '/components/hero/hero.component.yml');
    $this->assertFileExists($this->outputDir . '/components/hero/hero.twig');
  }

  /**
   * Schema correctness: top-level `required` array (no per-prop
   * required: true) + populated `examples` for every prop.
   */
  public function testSdcSchemaUsesTopLevelRequiredArrayAndExamples(): void {
    $component = $this->sampleComponent('hero', 'Hero', [
      ['form-input', 'heading', 'Heading', TRUE],
      ['form-input', 'subtitle', 'Subtitle', FALSE],
    ], []);

    (new SdcScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);

    $parsed = Yaml::parseFile($this->outputDir . '/components/hero/hero.component.yml');
    $this->assertSame(['heading'], $parsed['props']['required']);
    foreach ($parsed['props']['properties'] as $propName => $schema) {
      $this->assertArrayNotHasKey('required', $schema, sprintf('Prop %s carries per-prop required', $propName));
      $this->assertArrayHasKey('examples', $schema, sprintf('Prop %s missing examples', $propName));
    }
  }

  /**
   * Regression: components with zero props emit
   * `props.additionalProperties: FALSE` per the SDC spec
   * (Drupal.org annotated example requires this when properties
   * is empty). Catches a Drupal-side validation failure mode.
   */
  public function testSdcEmptyPropsEmitsAdditionalPropertiesFalse(): void {
    $component = $this->sampleComponent('empty', 'Empty', [], []);

    (new SdcScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);

    $parsed = Yaml::parseFile($this->outputDir . '/components/empty/empty.component.yml');
    $this->assertFalse($parsed['props']['additionalProperties']);
  }

  /**
   * Regression: components WITH props do NOT emit
   * additionalProperties — that key is only meaningful (and the
   * SDC spec only requires it) for the empty-properties case.
   */
  public function testSdcNonEmptyPropsDoesNotEmitAdditionalProperties(): void {
    $component = $this->sampleComponent('hero', 'Hero', [
      ['form-input', 'heading', 'Heading', FALSE],
    ], []);

    (new SdcScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);

    $parsed = Yaml::parseFile($this->outputDir . '/components/hero/hero.component.yml');
    $this->assertArrayNotHasKey('additionalProperties', $parsed['props']);
  }

  public function testSdcSchemaNeverEmitsRequiresReviewKey(): void {
    $component = $this->sampleComponent('mystery', 'Mystery', [
      ['form-weird-unknown-type', 'mystery', 'Mystery field', FALSE],
    ], []);

    (new SdcScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);

    $schemaContent = file_get_contents($this->outputDir . '/components/mystery/mystery.component.yml');
    $this->assertStringNotContainsString('#requires_review', $schemaContent);
  }

  /**
   * Slot rendering uses the SDC consumer convention `{{ slot_name }}`
   * — NOT twig template-inheritance `{% block %}`. Canvas page
   * editor expects the former for slots to be addressable.
   */
  public function testSdcTwigRendersSlotsAsExpressions(): void {
    $component = $this->sampleComponent('hero', 'Hero', [], [['cta-uuid', 'cta', 'CTA']]);

    (new SdcScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);

    $twig = file_get_contents($this->outputDir . '/components/hero/hero.twig');
    $this->assertStringContainsString('<div>{{ cta }}</div>', $twig);
    $this->assertStringNotContainsString('{% block', $twig);
  }

  public function testSdcTwigEmitsDivPerProp(): void {
    $component = $this->sampleComponent('hero', 'Hero', [
      ['form-input', 'heading', 'Heading', FALSE],
      ['form-input', 'subtitle', 'Subtitle', FALSE],
    ], []);

    (new SdcScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);

    $twig = file_get_contents($this->outputDir . '/components/hero/hero.twig');
    $this->assertStringContainsString('<div>{{ heading }}</div>', $twig);
    $this->assertStringContainsString('<div>{{ subtitle }}</div>', $twig);
  }

  public function testSdcEmitterReportsReviewNotesFromTranslator(): void {
    $component = $this->sampleComponent('hero', 'Hero', [
      ['form-weird-unknown-type', 'mystery', 'Mystery', FALSE],
      ['form-entity-browser', 'author', 'Author', FALSE],
    ], []);

    $result = (new SdcScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);

    $this->assertCount(2, $result->reviewNotes);
  }

  public function testCodeEmitterWritesJsComponentConfigFile(): void {
    $component = $this->sampleComponent('hero', 'Hero', [
      ['form-input', 'heading', 'Heading', FALSE],
    ], []);

    $result = (new CodeComponentScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);

    $this->assertContains('config/install/canvas.js_component.hero.yml', $result->filesWritten);
    $this->assertFileExists($this->outputDir . '/config/install/canvas.js_component.hero.yml');
  }

  /**
   * Verifies the emitted YAML matches the shape of Haven's
   * canvas.js_component.global_css.yml exactly:
   *
   * - `block_override: null` is present
   * - `dataDependencies` is NOT emitted (Haven omits it)
   * - Empty required/props/slots render as `{  }` (map) not `[  ]`
   *   (sequence)
   */
  /**
   * Combined Haven + Canvas-test-fixture shape verification:
   * block_override present, dependencies/required/props as `{  }`
   * maps when empty, dataDependencies present as empty list `[  ]`.
   */
  public function testCodeComponentEmptyComponentMatchesReferenceShape(): void {
    $component = $this->sampleComponent('empty', 'Empty', [], []);

    (new CodeComponentScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);

    $yaml = file_get_contents($this->outputDir . '/config/install/canvas.js_component.empty.yml');
    $this->assertStringContainsString('block_override: null', $yaml);
    $this->assertStringContainsString('dataDependencies: {  }', $yaml);
    $this->assertStringContainsString('dependencies: {  }', $yaml);
    $this->assertStringContainsString('required: {  }', $yaml);
    $this->assertStringContainsString('props: {  }', $yaml);
  }

  /**
   * SDC schema includes the `$schema` declaration at the top —
   * matches Mercury and other Canvas-shipping SDC components.
   */
  public function testSdcSchemaEmitsSchemaDeclaration(): void {
    $component = $this->sampleComponent('hero', 'Hero', [
      ['form-input', 'heading', 'Heading', FALSE],
    ], []);

    (new SdcScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);

    $parsed = Yaml::parseFile($this->outputDir . '/components/hero/hero.component.yml');
    $this->assertSame('https://git.drupalcode.org/project/drupal/-/raw/HEAD/core/assets/schemas/v1/metadata.schema.json', $parsed['$schema']);
  }

  /**
   * SDC image props use Canvas's `$ref` shape, matching Mercury.
   */
  public function testSdcImagePropUsesCanvasRef(): void {
    $component = $this->sampleComponent('hero', 'Hero', [
      ['form-image', 'image', 'Image', FALSE],
    ], []);

    (new SdcScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);

    $parsed = Yaml::parseFile($this->outputDir . '/components/hero/hero.component.yml');
    $this->assertSame(
      'json-schema-definitions://canvas.module/image',
      $parsed['props']['properties']['image']['$ref'],
    );
  }

  public function testCodeComponentYamlStructureIsCanvasInstallable(): void {
    $component = $this->sampleComponent('hero', 'Hero', [
      ['form-input', 'heading', 'Heading', TRUE],
      ['form-input', 'subtitle', 'Subtitle', FALSE],
    ], [['cta-uuid', 'cta', 'CTA']]);

    (new CodeComponentScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);

    $parsed = Yaml::parseFile($this->outputDir . '/config/install/canvas.js_component.hero.yml');
    $this->assertSame('hero', $parsed['machineName']);
    $this->assertSame(['heading'], $parsed['required']);
    foreach ($parsed['props'] as $propName => $schema) {
      $this->assertArrayNotHasKey('required', $schema, sprintf('Prop %s carries per-prop required', $propName));
      $this->assertArrayHasKey('examples', $schema);
    }
    $this->assertArrayHasKey('cta', $parsed['slots']);
    $this->assertArrayHasKey('original', $parsed['js']);
    $this->assertSame('', $parsed['js']['compiled']);
  }

  public function testCodeComponentJsxIsBarebones(): void {
    $component = $this->sampleComponent('hero', 'Hero', [
      ['form-input', 'heading', 'Heading', FALSE],
      ['form-input', 'subtitle', 'Subtitle', FALSE],
    ], [['cta-uuid', 'cta', 'CTA']]);

    (new CodeComponentScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);

    $parsed = Yaml::parseFile($this->outputDir . '/config/install/canvas.js_component.hero.yml');
    $jsx = $parsed['js']['original'];
    $this->assertStringContainsString('const Hero', $jsx);
    $this->assertStringContainsString('{ heading, subtitle, cta }', $jsx);
    $this->assertStringContainsString('<div>{heading}</div>', $jsx);
    $this->assertStringContainsString('<div>{subtitle}</div>', $jsx);
    $this->assertStringContainsString('<div>{cta}</div>', $jsx);
    $this->assertStringContainsString('export default Hero', $jsx);
    // Markup is intentionally barebones — no defensive renderers,
    // no semantic HTML, no opinions. Front-end dev iterates.
    $this->assertStringNotContainsString('renderValue', $jsx);
  }

  public function testCodeComponentSchemaNeverEmitsRequiresReviewKey(): void {
    $component = $this->sampleComponent('mystery', 'Mystery', [
      ['form-weird-unknown-type', 'mystery', 'Mystery field', FALSE],
    ], []);

    (new CodeComponentScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);

    $yaml = file_get_contents($this->outputDir . '/config/install/canvas.js_component.mystery.yml');
    $this->assertStringNotContainsString('#requires_review', $yaml);
  }

  public function testCodeEmitterReportsReviewNotesFromTranslator(): void {
    $component = $this->sampleComponent('hero', 'Hero', [
      ['form-link', 'cta', 'CTA', FALSE],
    ], []);

    $result = (new CodeComponentScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);

    $this->assertCount(1, $result->reviewNotes);
  }

  /**
   * Cross-validator regression: every variation of component shape
   * we can construct must emit a schema that passes
   * CanvasSchemaValidator. Catches future PropTranslator changes
   * that would generate Canvas-rejected output.
   *
   * @dataProvider emitterValidationProvider
   */
  public function testEmittedSchemaPassesCanvasValidator(
    string $componentId,
    string $label,
    array $fieldSpecs,
    array $slotSpecs,
  ): void {
    $component = $this->sampleComponent($componentId, $label, $fieldSpecs, $slotSpecs);
    $validator = new CanvasSchemaValidator();

    (new SdcScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);
    $sdcSchema = Yaml::parseFile($this->outputDir . "/components/$componentId/$componentId.component.yml");
    $sdcErrors = $validator->validate($sdcSchema, 'sdc');
    $this->assertSame([], $sdcErrors, "SDC validation errors for $componentId:\n" . implode("\n", $sdcErrors));

    (new CodeComponentScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);
    $codeSchema = Yaml::parseFile($this->outputDir . "/config/install/canvas.js_component.$componentId.yml");
    $codeErrors = $validator->validate($codeSchema, 'code');
    $this->assertSame([], $codeErrors, "Code Component validation errors for $componentId:\n" . implode("\n", $codeErrors));
  }

  public static function emitterValidationProvider(): array {
    return [
      'all simple types' => [
        'mixed', 'Mixed',
        [
          ['form-input', 'heading', 'Heading', TRUE],
          ['form-textarea', 'body', 'Body', FALSE],
          ['form-wysiwyg', 'rich', 'Rich', FALSE],
          ['form-checkbox-toggle', 'active', 'Active', FALSE],
          ['form-range-slider', 'opacity', 'Opacity', FALSE],
          ['form-colorpicker', 'brand', 'Brand color', FALSE],
        ],
        [],
      ],
      'object types' => [
        'objects', 'Objects',
        [
          ['form-image', 'image', 'Image', FALSE],
          ['form-link', 'cta', 'CTA', FALSE],
          ['form-entity-browser', 'author', 'Author', FALSE],
        ],
        [],
      ],
      'with slots' => [
        'sloty', 'Sloty',
        [['form-input', 'heading', 'Heading', FALSE]],
        [['cta-uuid', 'cta', 'CTA']],
      ],
      'empty component (default slot injected)' => [
        'empty', 'Empty',
        [],
        [],
      ],
      'unknown form-field falls back cleanly' => [
        'mystery', 'Mystery',
        [['form-weird-unknown-type', 'mystery', 'Mystery', FALSE]],
        [],
      ],
    ];
  }

  public function testSanitizationConvertsHyphenatedMachineNamesForJsx(): void {
    $component = $this->sampleComponent('image', 'Image', [
      ['form-select', 'image-size', 'Image size', FALSE],
      ['form-input', 'alt-tag', 'Alt', FALSE],
    ], []);

    (new CodeComponentScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);

    $parsed = Yaml::parseFile($this->outputDir . '/config/install/canvas.js_component.image.yml');
    $this->assertArrayHasKey('image_size', $parsed['props']);
    $this->assertArrayHasKey('alt_tag', $parsed['props']);
    $this->assertStringContainsString('{ image_size, alt_tag }', $parsed['js']['original']);
    $this->assertStringContainsString('{image_size}', $parsed['js']['original']);
  }

  /**
   * @param list<array{string, string, string, bool}> $fieldSpecs
   *   Tuples of (uid, machineName, title, required).
   * @param list<array{string, string, string}> $slotSpecs
   *   Tuples of (uuid, machineName, title).
   */
  private function sampleComponent(
    string $cohesionId,
    string $label,
    array $fieldSpecs,
    array $slotSpecs,
  ): NormalizedComponent {
    $fields = [];
    foreach ($fieldSpecs as [$uid, $machineName, $title, $required]) {
      $fields[] = new NormalizedField(
        cohesionFieldUuid: 'fld-' . $machineName,
        machineName: $machineName,
        title: $title,
        formFieldUid: $uid,
        modelType: NULL,
        settings: [],
        required: $required,
        translate: FALSE,
        defaultValue: NULL,
        requiresReview: FALSE,
      );
    }
    $slots = [];
    foreach ($slotSpecs as [$uuid, $machineName, $title]) {
      $slots[] = new NormalizedSlot(
        cohesionDropzoneUuid: $uuid,
        machineName: $machineName,
        title: $title,
      );
    }
    return new NormalizedComponent(
      cohesionComponentId: $cohesionId,
      cohesionUuid: 'comp-uuid-' . $cohesionId,
      label: $label,
      targetMachineName: $cohesionId,
      fields: $fields,
      slots: $slots,
    );
  }

  private function rrmdir(string $dir): void {
    if (!is_dir($dir)) {
      return;
    }
    foreach (scandir($dir) as $item) {
      if ($item === '.' || $item === '..') {
        continue;
      }
      $path = $dir . '/' . $item;
      is_dir($path) ? $this->rrmdir($path) : unlink($path);
    }
    rmdir($dir);
  }

}
