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
   * Empty-component shape matches canvas.js_component.hero.yml:
   * - `block_override: null` literal
   * - `dependencies` / `props` / `slots` / `dataDependencies` =
   *   empty map `{  }` (these keys are schema type `mapping`)
   * - `required` is OMITTED when empty (the canvas.schema.yml types
   *   it as `sequence`; emitting `required: {  }` would be a
   *   schema-type violation — silently rejected during validation,
   *   which excluded the component from Canvas's library palette).
   */
  public function testCodeComponentEmptyComponentMatchesReferenceShape(): void {
    $component = $this->sampleComponent('empty', 'Empty', [], []);

    (new CodeComponentScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);

    $yaml = file_get_contents($this->outputDir . '/config/install/canvas.js_component.empty.yml');
    $this->assertStringContainsString('block_override: null', $yaml);
    $this->assertStringContainsString('dataDependencies: {  }', $yaml);
    $this->assertStringContainsString('dependencies: {  }', $yaml);
    $this->assertStringNotContainsString('required:', $yaml);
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

  /**
   * Code Component prop keys are camelCased from the title — matches
   * Canvas's `getPropMachineName(name) => camelCase(name)`
   * (`ui/src/features/code-editor/utils/utils.ts:20`). Without this,
   * the first save in Canvas's code editor re-keys everything to
   * camelCase(title), breaking the JSX which referenced the
   * original key.
   *
   * Note that SDC output (`SdcScaffoldEmitter`) still uses
   * snake_case via `sanitizedPropName()` — verified against the
   * canvas_test_sdc reference corpus (`text_limited`,
   * `relative_link_limited`, etc.).
   */
  public function testCodeComponentPropKeysAreCamelCasedFromTitle(): void {
    $component = $this->sampleComponent('image', 'Image', [
      ['form-select', 'image-size', 'Image size', FALSE],
      ['form-input', 'alt-tag', 'Alt tag', FALSE],
      ['form-wysiwyg', 'body_field', 'WYSIWYG', FALSE],
    ], []);

    (new CodeComponentScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);

    $parsed = Yaml::parseFile($this->outputDir . '/config/install/canvas.js_component.image.yml');
    $this->assertArrayHasKey('imageSize', $parsed['props']);
    $this->assertArrayHasKey('altTag', $parsed['props']);
    $this->assertArrayHasKey('wysiwyg', $parsed['props']);
    $this->assertStringContainsString('{ imageSize, altTag, wysiwyg }', $parsed['js']['original']);
    $this->assertStringContainsString('<FormattedText>{wysiwyg}</FormattedText>', $parsed['js']['original']);
    $this->assertStringContainsString("import FormattedText from '@/lib/FormattedText';", $parsed['js']['original']);
  }

  /**
   * Digit-leading identifiers get a `cg` prefix so JSX parses and
   * Canvas's machineName constraint
   * (`/^[a-z]([a-zA-Z0-9_-]*[a-zA-Z0-9])*$/`) is satisfied:
   *
   *   - Code Component prop key (camelCase): "5050" → "cg5050"
   *   - SDC prop key (snake_case):           "5050" → "cg_5050"
   *   - Component machineName (snake_case):  "50_50" → "cg_50_50"
   *
   * Regression: a real-world "50/50" Cohesion component scaffolded
   * with `machineName: 50_50` and JSX `const 5050 = ({ ... })` —
   * Canvas's code editor failed to open the component because the
   * JSX couldn't be parsed.
   */
  public function testDigitLeadingNamesGetCgPrefix(): void {
    $component = new NormalizedComponent(
      cohesionComponentId: 'cpt_50_50',
      cohesionUuid: 'comp-50-50',
      label: '50/50',
      targetMachineName: 'cg_50_50',
      fields: [
        new NormalizedField(
          cohesionFieldUuid: 'fld-1',
          machineName: '50_split',
          title: '50/50 split',
          formFieldUid: 'form-input',
          modelType: NULL,
          settings: [],
          required: FALSE,
          translate: FALSE,
          defaultValue: NULL,
          requiresReview: FALSE,
        ),
      ],
      slots: [],
    );

    (new CodeComponentScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);
    (new SdcScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);

    $codeParsed = Yaml::parseFile($this->outputDir . '/config/install/canvas.js_component.cg_50_50.yml');
    $this->assertArrayHasKey('cg5050Split', $codeParsed['props']);
    $this->assertSame('cg_50_50', $codeParsed['machineName']);
    $this->assertStringContainsString('{ cg5050Split }', $codeParsed['js']['original']);

    $sdcParsed = Yaml::parseFile($this->outputDir . '/components/cg_50_50/cg_50_50.component.yml');
    $this->assertArrayHasKey('cg_50_split', $sdcParsed['props']['properties']);
  }

  /**
   * SDC Twig template for WYSIWYG (form-wysiwyg) props emits the
   * `|raw` filter — Twig auto-escapes string variables by default,
   * which renders `<p>example</p>` as literal text. Equivalent of
   * the `<FormattedText>` wrapper on the JSX side.
   */
  public function testSdcTwigUsesRawFilterForWysiwygProps(): void {
    $component = $this->sampleComponent('article', 'Article', [
      ['form-wysiwyg', 'body', 'Body', FALSE],
      ['form-input', 'title', 'Title', FALSE],
    ], []);

    (new SdcScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);

    $twig = file_get_contents($this->outputDir . '/components/article/article.twig');
    $this->assertStringContainsString('{{ body|raw }}', $twig);
    $this->assertStringContainsString('{{ title }}', $twig);
    $this->assertStringNotContainsString('{{ title|raw }}', $twig);
  }

  /**
   * Object-shaped props (from `$ref: canvas.module/*`) must render
   * sub-properties, not the whole value — Drupal's renderer chokes
   * on `{{ image }}` when image is `{src, alt, width, height}`
   * with: "`src` is an invalid render array key. Value should be an
   * array but got a string."
   *
   * Regression: real-world Cohesion components scaffolded with image
   * / video / entity-reference props crashed Canvas's component
   * preview because every prop got the generic `{{ propname }}`
   * rendering.
   */
  public function testSdcTwigUsesShapeAwareRenderingForObjectProps(): void {
    $component = $this->sampleComponent('media_card', 'Media Card', [
      ['form-image', 'media', 'Media', FALSE],
      ['form-video-embed', 'clip', 'Clip', FALSE],
      ['form-entity-reference', 'related', 'Related', FALSE],
      ['form-input', 'caption', 'Caption', FALSE],
    ], []);

    (new SdcScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);

    $twig = file_get_contents($this->outputDir . '/components/media_card/media_card.twig');

    // Image: sub-property access guarded by {% if %}.
    $this->assertStringContainsString('{% if media %}<img src="{{ media.src }}" alt="{{ media.alt }}">{% endif %}', $twig);
    $this->assertStringNotContainsString('{{ media }}', $twig);

    // Video: same pattern, src + poster sub-props.
    $this->assertStringContainsString('{% if clip %}<video src="{{ clip.src }}" poster="{{ clip.poster }}"></video>{% endif %}', $twig);

    // Entity reference: comment placeholder (themer-dependent rendering).
    $this->assertStringContainsString('related: entity-reference object prop', $twig);

    // Scalar prop unchanged — plain {{ }} works.
    $this->assertStringContainsString('{{ caption }}', $twig);
  }

  /**
   * Regression: real-world Rich Text component (`cpt_rich_text`)
   * with a WYSIWYG field and two form-selects whose first option
   * is the empty-string "no selection" placeholder. The original
   * emitter kept `''` in `enum` but couldn't add it to `meta:enum`
   * (empty string isn't a valid Drupal config map key) — Canvas's
   * checkPropMetaEnumKeys() then silently rejected the whole
   * component, dropping it from the library palette and falling
   * back to plain inputs for all props (including the WYSIWYG one,
   * which lost its CKEditor).
   *
   * Verifies the fix produces output that:
   *   - has no empty string in either `enum` or `meta:enum`
   *   - omits `required:` rather than emitting `{  }`
   *   - keys props by camelCase(title) so Canvas's resave is
   *     idempotent (`wysiwyg`, `spacingOptions`, `select`)
   *   - wraps the WYSIWYG prop in `<FormattedText>` so HTML
   *     content actually renders in the JSX preview
   */
  public function testRichTextComponentMatchesCorrectedShape(): void {
    $wysiwygField = new NormalizedField(
      cohesionFieldUuid: 'fld-text',
      machineName: 'text',
      title: 'WYSIWYG',
      formFieldUid: 'form-wysiwyg',
      modelType: NULL,
      settings: [],
      required: FALSE,
      translate: FALSE,
      defaultValue: NULL,
      requiresReview: FALSE,
    );
    $spacingField = new NormalizedField(
      cohesionFieldUuid: 'fld-spacing',
      machineName: 'spacing_options',
      title: 'Spacing options',
      formFieldUid: 'form-select',
      modelType: NULL,
      settings: [
        'options' => [
          ['label' => 'None', 'value' => ''],
          ['label' => 'Padding top bottom large', 'value' => 'coh-style-padding-top-bottom-large'],
          ['label' => 'Padding top bottom small', 'value' => 'coh-style-padding-top-bottom-small'],
        ],
      ],
      required: FALSE,
      translate: FALSE,
      defaultValue: NULL,
      requiresReview: FALSE,
    );
    $colorField = new NormalizedField(
      cohesionFieldUuid: 'fld-select',
      machineName: 'select',
      title: 'Select',
      formFieldUid: 'form-select',
      modelType: NULL,
      settings: [
        'options' => [
          ['label' => 'Default', 'value' => ''],
          ['label' => 'White text', 'value' => 'coh-style-text-color-dark-background'],
        ],
      ],
      required: FALSE,
      translate: FALSE,
      defaultValue: NULL,
      requiresReview: FALSE,
    );
    $component = new NormalizedComponent(
      cohesionComponentId: 'cpt_rich_text',
      cohesionUuid: 'comp-rich-text',
      label: 'Rich Text',
      targetMachineName: 'cg_rich_text',
      fields: [$wysiwygField, $spacingField, $colorField],
      slots: [],
    );

    (new CodeComponentScaffoldEmitter(new PropTranslator()))->emit($component, $this->outputDir);

    $parsed = Yaml::parseFile($this->outputDir . '/config/install/canvas.js_component.cg_rich_text.yml');

    $this->assertSame(['wysiwyg', 'spacingOptions', 'select'], array_keys($parsed['props']));

    $this->assertNotContains('', $parsed['props']['spacingOptions']['enum']);
    $this->assertCount(2, $parsed['props']['spacingOptions']['enum']);
    $this->assertArrayNotHasKey('', $parsed['props']['spacingOptions']['meta:enum']);

    $this->assertNotContains('', $parsed['props']['select']['enum']);
    $this->assertCount(1, $parsed['props']['select']['enum']);

    $this->assertArrayNotHasKey('required', $parsed);

    $this->assertStringContainsString("import FormattedText from '@/lib/FormattedText';", $parsed['js']['original']);
    $this->assertStringContainsString('<FormattedText>{wysiwyg}</FormattedText>', $parsed['js']['original']);
    $this->assertStringContainsString('{ wysiwyg, spacingOptions, select }', $parsed['js']['original']);

    $errors = (new \Drupal\content_graph_canvas_scaffold\CanvasSchemaValidator())
      ->validate($parsed, 'code');
    $this->assertSame([], $errors, 'Validator should accept the emitted Rich Text component clean: ' . implode('; ', $errors));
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
