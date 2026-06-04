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
          ['label' => 'Original', 'value' => ''],
          ['label' => 'Large (W1024)', 'value' => 'coh_large'],
          ['label' => 'Medium (W768)', 'value' => 'coh_medium'],
        ],
      ],
      required: FALSE, translate: FALSE, defaultValue: NULL, requiresReview: FALSE,
    );
    $result = (new PropTranslator())->translate($field);
    $this->assertSame(['', 'coh_large', 'coh_medium'], $result->schema['enum']);
    $this->assertSame([
      '' => 'Original',
      'coh_large' => 'Large (W1024)',
      'coh_medium' => 'Medium (W768)',
    ], $result->schema['meta:enum']);
    $this->assertSame([''], $result->schema['examples']);
    $this->assertNull($result->reviewNote);
  }

  /**
   * Real bug from Canvas config import: enum values containing dots
   * (e.g. "1.5") fail when used as keys in `meta:enum` because
   * Drupal config storage doesn't allow dots in map keys. The
   * translator preserves the value in `enum` but skips the label
   * for that specific value and emits a review note.
   */
  public function testFormSelectDropsMetaEnumLabelsForDotContainingValues(): void {
    $field = new NormalizedField(
      cohesionFieldUuid: 'uuid', machineName: 'mn', title: 'Scale',
      formFieldUid: 'form-select', modelType: NULL,
      settings: [
        'options' => [
          ['label' => 'Default', 'value' => 'default'],
          ['label' => '1.5x', 'value' => '1.5'],
          ['label' => '2x', 'value' => '2.0'],
          ['label' => 'Triple', 'value' => 'triple'],
        ],
      ],
      required: FALSE, translate: FALSE, defaultValue: NULL, requiresReview: FALSE,
    );
    $result = (new PropTranslator())->translate($field);
    // All four values land in enum (the sequence accepts dots).
    $this->assertSame(['default', '1.5', '2.0', 'triple'], $result->schema['enum']);
    // Only the non-dot values get labels (the map keys must not contain dots).
    $this->assertSame([
      'default' => 'Default',
      'triple' => 'Triple',
    ], $result->schema['meta:enum']);
    $this->assertNotNull($result->reviewNote);
    $this->assertStringContainsString('1.5', $result->reviewNote);
    $this->assertStringContainsString('2.0', $result->reviewNote);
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

  public function testFormColorpickerProducesStringWithHexExample(): void {
    $result = (new PropTranslator())->translate($this->field('form-colorpicker', 'Brand color'));
    $this->assertSame('string', $result->schema['type']);
    $this->assertSame(['#000000'], $result->schema['examples']);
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

  public function testFormVideoEmbedProducesUrlStringProp(): void {
    $result = (new PropTranslator())->translate($this->field('form-video-embed', 'Video'));
    $this->assertSame('string', $result->schema['type']);
    $this->assertSame('uri-reference', $result->schema['format']);
    $this->assertSame(['/'], $result->schema['examples']);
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
