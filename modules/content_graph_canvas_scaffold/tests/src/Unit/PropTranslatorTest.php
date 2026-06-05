<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_canvas_scaffold\Unit;

use Drupal\content_graph_canvas_scaffold\NormalizedField;
use Drupal\content_graph_canvas_scaffold\PropTranslator;
use Drupal\content_graph_canvas_scaffold\PropTranslatorInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Drupal\content_graph_canvas_scaffold\PropTranslator
 */
#[Group('content_graph_canvas_scaffold')]
final class PropTranslatorTest extends TestCase {

  /**
   * Regression: form-textarea emits `pattern: "(.|\r?\n)*"` so
   * Canvas renders a multi-line textarea instead of a single-line
   * input. Convention used by Mercury, Haven, and Byte.
   */
  public function testFormTextareaEmitsMultilinePattern(): void {
    $result = (new PropTranslator())->translate($this->field('form-textarea', 'Body'));
    $this->assertSame('string', $result->schema['type']);
    $this->assertSame("(.|\\r?\\n)*", $result->schema['pattern']);
  }

  /**
   * Regression: form-input does NOT emit the multi-line pattern —
   * single-line input is the default behavior we want.
   */
  public function testFormInputDoesNotEmitMultilinePattern(): void {
    $result = (new PropTranslator())->translate($this->field('form-input', 'Heading'));
    $this->assertArrayNotHasKey('pattern', $result->schema);
  }

  public function testFormInputProducesStringPropWithExample(): void {
    $result = (new PropTranslator())->translate($this->field('form-input', 'Heading'));
    $this->assertSame('string', $result->schema['type']);
    $this->assertSame('Heading', $result->schema['title']);
    $this->assertNotEmpty($result->schema['examples']);
    $this->assertNull($result->reviewNote);
  }

  /**
   * WYSIWYG props use Canvas's documented rich-text shape:
   * `type: string` + `contentMediaType: text/html` +
   * `x-formatting-context: block`. Matches Mercury, Haven, and
   * Byte themes. Canvas renders a WYSIWYG editor on the prop;
   * no review note needed because the schema is fully correct.
   */
  public function testFormWysiwygProducesCanvasRichTextShape(): void {
    $result = (new PropTranslator())->translate($this->field('form-wysiwyg', 'Body'));
    $this->assertSame('string', $result->schema['type']);
    $this->assertSame('text/html', $result->schema['contentMediaType']);
    $this->assertSame('block', $result->schema['x-formatting-context']);
    $this->assertStringStartsWith('<p>', $result->schema['examples'][0]);
    $this->assertArrayNotHasKey('#wysiwyg', $result->schema);
    $this->assertArrayNotHasKey('#requires_review', $result->schema);
    $this->assertNull($result->reviewNote);
  }

  public function testFormSelectWithNoOptionsOmitsEnumAndEmitsReviewNote(): void {
    $result = (new PropTranslator())->translate($this->field('form-select', 'Size'));
    $this->assertSame('string', $result->schema['type']);
    $this->assertArrayNotHasKey('enum', $result->schema);
    $this->assertArrayNotHasKey('#requires_review', $result->schema);
    $this->assertNotNull($result->reviewNote);
  }

  public function testFormSelectExtractsOptionsAndOmitsReviewNote(): void {
    $field = new NormalizedField(
      cohesionFieldUuid: 'uuid', machineName: 'mn', title: 'Image size',
      formFieldUid: 'form-select', modelType: NULL,
      settings: [
        'options' => [
          ['label' => 'Large (W1024)', 'value' => 'coh_large'],
          ['label' => 'Medium (W768)', 'value' => 'coh_medium'],
        ],
      ],
      required: FALSE, translate: FALSE, defaultValue: NULL, requiresReview: FALSE,
    );
    $result = (new PropTranslator())->translate($field);
    $this->assertSame(['coh_large', 'coh_medium'], $result->schema['enum']);
    $this->assertSame([
      'coh_large' => 'Large (W1024)',
      'coh_medium' => 'Medium (W768)',
    ], $result->schema['meta:enum']);
    $this->assertSame(['coh_large'], $result->schema['examples']);
    $this->assertNull($result->reviewNote);
  }

  /**
   * Empty-string enum values (Cohesion's "no selection" placeholder)
   * must be DROPPED from `enum` entirely, not just from `meta:enum`.
   * Canvas's JavaScriptComponent::checkPropMetaEnumKeys() rejects
   * any component where an enum value has no matching meta:enum
   * entry — and an empty-string key is forbidden by Drupal config
   * storage, so we can never add it to meta:enum. Dropping from
   * enum is the only valid resolution.
   *
   * The Cohesion "no selection" semantics are modeled by making the
   * prop optional (not listed in `required[]`).
   *
   * Regression: real-world Rich Text component scaffolded with `''`
   * in enum but no `''` in meta:enum caused checkRequirements() to
   * fail silently — component fell out of Canvas's library palette
   * and CKE never appeared for the WYSIWYG prop.
   */
  public function testFormSelectDropsEmptyValueFromEnum(): void {
    $field = new NormalizedField(
      cohesionFieldUuid: 'uuid', machineName: 'mn', title: 'Size',
      formFieldUid: 'form-select', modelType: NULL,
      settings: [
        'options' => [
          ['label' => 'Default', 'value' => ''],
          ['label' => 'Large', 'value' => 'large'],
        ],
      ],
      required: FALSE, translate: FALSE, defaultValue: NULL, requiresReview: FALSE,
    );
    $result = (new PropTranslator())->translate($field);
    $this->assertSame(['large'], $result->schema['enum']);
    $this->assertSame(['large' => 'Large'], $result->schema['meta:enum']);
  }

  /**
   * SVG markup as an enum value (operator-saved SVG icons in
   * Cohesion's form-select choices) is DROPPED ENTIRELY — not
   * kept in `enum`. Canvas's dropdown UI would render the markup
   * as raw text anyway, and it indicates source-side misuse of
   * form-select for what should have been a different field type.
   * Operator gets a review note explaining the situation.
   */
  public function testFormSelectDropsSvgValuesEntirely(): void {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0"/></svg>';
    $field = new NormalizedField(
      cohesionFieldUuid: 'uuid', machineName: 'mn', title: 'Icon',
      formFieldUid: 'form-select', modelType: NULL,
      settings: [
        'options' => [
          ['label' => 'House icon', 'value' => $svg],
          ['label' => 'None', 'value' => 'none'],
        ],
      ],
      required: FALSE, translate: FALSE, defaultValue: NULL, requiresReview: FALSE,
    );
    $result = (new PropTranslator())->translate($field);
    $this->assertNotContains($svg, $result->schema['enum']);
    $this->assertSame(['none'], $result->schema['enum']);
    $this->assertSame(['none' => 'None'], $result->schema['meta:enum']);
    $this->assertNotNull($result->reviewNote);
    $this->assertStringContainsString('markup', $result->reviewNote);
  }

  /**
   * If ALL options are markup-y, the entire enum disappears and we
   * fall back to plain string + the no-options review note.
   */
  public function testFormSelectAllSvgOptionsFallsBackToPlainString(): void {
    $field = new NormalizedField(
      cohesionFieldUuid: 'uuid', machineName: 'mn', title: 'Icon',
      formFieldUid: 'form-select', modelType: NULL,
      settings: [
        'options' => [
          ['label' => 'Icon A', 'value' => '<svg>A</svg>'],
          ['label' => 'Icon B', 'value' => '<svg>B</svg>'],
        ],
      ],
      required: FALSE, translate: FALSE, defaultValue: NULL, requiresReview: FALSE,
    );
    $result = (new PropTranslator())->translate($field);
    $this->assertArrayNotHasKey('enum', $result->schema);
    $this->assertSame('string', $result->schema['type']);
    $this->assertNotNull($result->reviewNote);
  }

  /**
   * Values that violate Drupal config map-key rules — `"1.5"` (dot
   * reserved as config-path separator), `"2rem"` / `"16xl"`
   * (leading-digit-with-letter is neither numeric nor identifier-
   * shaped) — must drop from BOTH `enum` and `meta:enum`. Canvas's
   * checkPropMetaEnumKeys() requires every enum value to have a
   * matching meta:enum key; keeping the value in enum without a
   * label would fail validation and silently exclude the component
   * from the library.
   *
   * Operator gets a review note enumerating dropped values so they
   * can rename source-side if needed.
   */
  public function testFormSelectDropsUnsafeMapKeysFromEnum(): void {
    $field = new NormalizedField(
      cohesionFieldUuid: 'uuid', machineName: 'mn', title: 'Spacing',
      formFieldUid: 'form-select', modelType: NULL,
      settings: [
        'options' => [
          ['label' => 'Default', 'value' => 'default'],
          ['label' => '1.5x', 'value' => '1.5'],
          ['label' => '2 rem', 'value' => '2rem'],
          ['label' => 'Triple', 'value' => 'triple'],
        ],
      ],
      required: FALSE, translate: FALSE, defaultValue: NULL, requiresReview: FALSE,
    );
    $result = (new PropTranslator())->translate($field);
    $this->assertSame(['default', 'triple'], $result->schema['enum']);
    $this->assertSame([
      'default' => 'Default',
      'triple' => 'Triple',
    ], $result->schema['meta:enum']);
    $this->assertNotNull($result->reviewNote);
    $this->assertStringContainsString('1.5', $result->reviewNote);
    $this->assertStringContainsString('2rem', $result->reviewNote);
  }

  /**
   * Numeric-only-with-separators keys (Mercury uses `2:1`, `16:9`
   * for aspect ratios) MUST remain valid — they pass Drupal's
   * map-key validator because they're not letter-containing.
   */
  public function testFormSelectKeepsLabelsForNumericSeparatorKeys(): void {
    $field = new NormalizedField(
      cohesionFieldUuid: 'uuid', machineName: 'mn', title: 'Aspect ratio',
      formFieldUid: 'form-select', modelType: NULL,
      settings: [
        'options' => [
          ['label' => '2×1', 'value' => '2:1'],
          ['label' => '16×9', 'value' => '16:9'],
          ['label' => 'Square', 'value' => '1:1'],
        ],
      ],
      required: FALSE, translate: FALSE, defaultValue: NULL, requiresReview: FALSE,
    );
    $result = (new PropTranslator())->translate($field);
    $this->assertSame([
      '2:1' => '2×1',
      '16:9' => '16×9',
      '1:1' => 'Square',
    ], $result->schema['meta:enum']);
    $this->assertNull($result->reviewNote);
  }

  public function testFormSelectSkipsMalformedOptionEntries(): void {
    $field = new NormalizedField(
      cohesionFieldUuid: 'uuid', machineName: 'mn', title: 'Choice',
      formFieldUid: 'form-select', modelType: NULL,
      settings: [
        'options' => [
          'not-an-array',
          ['label' => 'No value here'],
          ['label' => 'Good', 'value' => 'good'],
        ],
      ],
      required: FALSE, translate: FALSE, defaultValue: NULL, requiresReview: FALSE,
    );
    $result = (new PropTranslator())->translate($field);
    $this->assertSame(['good'], $result->schema['enum']);
    $this->assertSame(['good' => 'Good'], $result->schema['meta:enum']);
  }

  /**
   * Both SDC and Code Component targets emit the Canvas-recognized
   * `$ref` for image props — matches the convention Mercury and
   * other Canvas-shipping SDC components use. Canvas auto-wires a
   * media entity reference when this `$ref` is present.
   */
  public function testFormImageUsesCanvasRefForBothTargets(): void {
    $sdcResult = (new PropTranslator())->translate(
      $this->field('form-image', 'Image'),
      PropTranslatorInterface::TARGET_SDC,
    );
    $codeResult = (new PropTranslator())->translate(
      $this->field('form-image', 'Image'),
      PropTranslatorInterface::TARGET_CODE,
    );
    foreach ([$sdcResult, $codeResult] as $result) {
      $this->assertSame('json-schema-definitions://canvas.module/image', $result->schema['$ref']);
      $this->assertSame('object', $result->schema['type']);
      $this->assertArrayNotHasKey('properties', $result->schema);
      $this->assertNotEmpty($result->schema['examples']);
      $this->assertNull($result->reviewNote);
    }
  }

  /**
   * Link props emit a scalar URL string matching Canvas's
   * canvas_test_code_components_with_link_prop reference. Cohesion's
   * link title is sacrificed; a review note flags it.
   */
  public function testFormLinkProducesScalarUrlStringWithReviewNote(): void {
    $result = (new PropTranslator())->translate($this->field('form-link', 'CTA'));
    $this->assertSame('string', $result->schema['type']);
    $this->assertSame('uri-reference', $result->schema['format']);
    $this->assertSame(['/'], $result->schema['examples']);
    $this->assertNotNull($result->reviewNote);
    $this->assertStringContainsString('form-link', $result->reviewNote);
  }

  public function testFormCheckboxToggleProducesBooleanWithExample(): void {
    $result = (new PropTranslator())->translate($this->field('form-checkbox-toggle', 'Active'));
    $this->assertSame('boolean', $result->schema['type']);
    $this->assertSame([FALSE], $result->schema['examples']);
  }

  /**
   * Color picker props are plain strings — Canvas's
   * JsonSchemaStringFormat enum rejects `format: color` with a
   * ValueError on import. Review note suggests contrib alternatives.
   */
  public function testFormColorpickerProducesPlainStringWithReviewNote(): void {
    $result = (new PropTranslator())->translate($this->field('form-colorpicker', 'Brand color'));
    $this->assertSame('string', $result->schema['type']);
    $this->assertArrayNotHasKey('format', $result->schema);
    $this->assertSame(['#000000'], $result->schema['examples']);
    $this->assertNotNull($result->reviewNote);
    $this->assertStringContainsString('color_field', $result->reviewNote);
  }

  public function testFormRangeSliderProducesNumberWithExample(): void {
    $result = (new PropTranslator())->translate($this->field('form-range-slider', 'Opacity'));
    $this->assertSame('number', $result->schema['type']);
    $this->assertSame([0], $result->schema['examples']);
  }

  /**
   * Entity-ref props use Canvas's content-entity-reference $ref —
   * matches canvas_test_sdc_content_entity_ref/contributor-card and
   * canvas_test_code_components_content_entity_ref/article shapes.
   * Default x-allowed-entity-type-id: node; operator adjusts via
   * the review note.
   */
  public function testFormEntityBrowserUsesContentEntityReferenceRef(): void {
    $result = (new PropTranslator())->translate($this->field('form-entity-browser', 'Reference'));
    $this->assertSame('object', $result->schema['type']);
    $this->assertSame('json-schema-definitions://canvas.module/content-entity-reference', $result->schema['$ref']);
    $this->assertSame('node', $result->schema['x-allowed-entity-type-id']);
    $this->assertArrayNotHasKey('examples', $result->schema);
    $this->assertNotNull($result->reviewNote);
  }

  public function testFormEntityReferenceUsesContentEntityReferenceRef(): void {
    $result = (new PropTranslator())->translate($this->field('form-entity-reference', 'Linked'));
    $this->assertSame('json-schema-definitions://canvas.module/content-entity-reference', $result->schema['$ref']);
    $this->assertNotNull($result->reviewNote);
  }

  /**
   * Video props use Canvas's `canvas.module/video` $ref. Example
   * shape `{src, poster}` from Canvas's own UI fixture.
   */
  public function testFormVideoEmbedUsesCanvasVideoRef(): void {
    $result = (new PropTranslator())->translate($this->field('form-video-embed', 'Video'));
    $this->assertSame('object', $result->schema['type']);
    $this->assertSame('json-schema-definitions://canvas.module/video', $result->schema['$ref']);
    $this->assertArrayHasKey('src', $result->schema['examples'][0]);
    $this->assertArrayHasKey('poster', $result->schema['examples'][0]);
  }

  public function testFormYoutubeEmbedProducesUrlStringProp(): void {
    $result = (new PropTranslator())->translate($this->field('form-youtube-embed', 'YouTube'));
    $this->assertSame('string', $result->schema['type']);
    $this->assertSame('uri-reference', $result->schema['format']);
  }

  public function testFormFieldRepeaterProducesArrayWithStringItems(): void {
    $result = (new PropTranslator())->translate($this->field('form-field-repeater', 'Items'));
    $this->assertSame('array', $result->schema['type']);
    $this->assertSame(['type' => 'string'], $result->schema['items']);
    $this->assertNotNull($result->reviewNote);
  }

  public function testUnknownFormFieldFallsBackToStringWithReviewNote(): void {
    $result = (new PropTranslator())->translate($this->field('form-weird-custom-type', 'Mystery'));
    $this->assertSame('string', $result->schema['type']);
    $this->assertArrayNotHasKey('#requires_review', $result->schema);
    $this->assertNotNull($result->reviewNote);
    $this->assertStringContainsString('form-weird-custom-type', $result->reviewNote);
  }

  /**
   * Schemas must NEVER carry `required: true` per-prop. The emitter
   * builds the top-level `required: []` array from
   * NormalizedField::required instead.
   */
  public function testTranslatorNeverEmitsPerPropRequiredKey(): void {
    $field = new NormalizedField(
      cohesionFieldUuid: 'x', machineName: 'x', title: 'X',
      formFieldUid: 'form-input', modelType: NULL, settings: [],
      required: TRUE, translate: FALSE, defaultValue: NULL, requiresReview: FALSE,
    );
    $result = (new PropTranslator())->translate($field);
    $this->assertArrayNotHasKey('required', $result->schema);
  }

  /**
   * Every emitted schema (except content-entity-reference types,
   * which Canvas accepts without examples per
   * canvas_test_sdc_content_entity_ref reference) has at least one
   * example so Canvas validation passes for required props.
   */
  public function testEveryTypeEmitsExamples(): void {
    $types = [
      'form-input', 'form-textarea', 'form-wysiwyg', 'form-select',
      'form-image', 'form-link', 'form-checkbox-toggle', 'form-colorpicker',
      'form-range-slider', 'form-field-repeater', 'form-input-hidden',
      'form-youtube-embed', 'form-video-embed', 'form-totally-unknown',
    ];
    $translator = new PropTranslator();
    foreach ($types as $type) {
      $result = $translator->translate($this->field($type, 'Field'));
      $this->assertArrayHasKey('examples', $result->schema, sprintf('%s missing examples', $type));
      $this->assertNotEmpty($result->schema['examples'], sprintf('%s has empty examples', $type));
    }
  }

  private function field(string $uid, string $title): NormalizedField {
    return new NormalizedField(
      cohesionFieldUuid: 'uuid', machineName: 'mn', title: $title,
      formFieldUid: $uid, modelType: NULL, settings: [],
      required: FALSE, translate: FALSE, defaultValue: NULL, requiresReview: FALSE,
    );
  }

}
