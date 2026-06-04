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

  public function testFormWysiwygProducesStringPropAndReviewNote(): void {
    $result = (new PropTranslator())->translate($this->field('form-wysiwyg', 'Body'));
    $this->assertSame('string', $result->schema['type']);
    $this->assertArrayNotHasKey('#wysiwyg', $result->schema);
    $this->assertArrayNotHasKey('#requires_review', $result->schema);
    $this->assertNotNull($result->reviewNote);
    $this->assertStringContainsString('form-wysiwyg', $result->reviewNote);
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

  public function testFormImageSdcTargetProducesConcreteObjectShape(): void {
    $result = (new PropTranslator())->translate(
      $this->field('form-image', 'Image'),
      PropTranslatorInterface::TARGET_SDC,
    );
    $this->assertSame('object', $result->schema['type']);
    $this->assertArrayHasKey('properties', $result->schema);
    $this->assertArrayHasKey('src', $result->schema['properties']);
    $this->assertArrayHasKey('alt', $result->schema['properties']);
    $this->assertNotEmpty($result->schema['examples']);
    $this->assertNull($result->reviewNote);
  }

  public function testFormImageCodeTargetUsesCanvasRef(): void {
    $result = (new PropTranslator())->translate(
      $this->field('form-image', 'Image'),
      PropTranslatorInterface::TARGET_CODE,
    );
    $this->assertSame('object', $result->schema['type']);
    $this->assertSame('json-schema-definitions://canvas.module/image', $result->schema['$ref']);
    $this->assertArrayNotHasKey('properties', $result->schema);
    $this->assertNotEmpty($result->schema['examples']);
  }

  public function testFormLinkProducesConcreteObjectShapeWithExample(): void {
    $result = (new PropTranslator())->translate($this->field('form-link', 'CTA'));
    $this->assertSame('object', $result->schema['type']);
    $this->assertSame(['type' => 'string', 'format' => 'uri-reference'], $result->schema['properties']['url']);
    $this->assertSame('/', $result->schema['examples'][0]['url']);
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

  public function testFormEntityBrowserProducesIntegerWithReviewNote(): void {
    $result = (new PropTranslator())->translate($this->field('form-entity-browser', 'Reference'));
    $this->assertSame('integer', $result->schema['type']);
    $this->assertSame([1], $result->schema['examples']);
    $this->assertNotNull($result->reviewNote);
  }

  public function testFormEntityReferenceProducesIntegerWithReviewNote(): void {
    $result = (new PropTranslator())->translate($this->field('form-entity-reference', 'Linked'));
    $this->assertSame('integer', $result->schema['type']);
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
   * Every emitted schema should have at least one example — Canvas
   * validation rejects required props without examples, and we want
   * non-required props to follow the same shape for consistency.
   */
  public function testEveryTypeEmitsExamples(): void {
    $types = [
      'form-input', 'form-textarea', 'form-wysiwyg', 'form-select',
      'form-image', 'form-link', 'form-checkbox-toggle', 'form-colorpicker',
      'form-range-slider', 'form-entity-browser', 'form-entity-reference',
      'form-field-repeater', 'form-input-hidden', 'form-youtube-embed',
      'form-video-embed', 'form-totally-unknown',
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
