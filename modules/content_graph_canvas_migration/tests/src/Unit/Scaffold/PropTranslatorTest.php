<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_canvas_migration\Unit\Scaffold;

use Drupal\content_graph_canvas_migration\Scaffold\NormalizedField;
use Drupal\content_graph_canvas_migration\Scaffold\PropTranslator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Drupal\content_graph_canvas_migration\Scaffold\PropTranslator
 */
#[Group('content_graph_canvas_migration')]
final class PropTranslatorTest extends TestCase {

  public function testFormInputProducesStringProp(): void {
    $schema = (new PropTranslator())->translate($this->field('form-input', 'Heading'));
    $this->assertSame('string', $schema['type']);
    $this->assertSame('Heading', $schema['title']);
  }

  public function testFormWysiwygMarksHintForRawRendering(): void {
    $schema = (new PropTranslator())->translate($this->field('form-wysiwyg', 'Body'));
    $this->assertSame('string', $schema['type']);
    $this->assertTrue($schema['#wysiwyg']);
  }

  public function testFormSelectWithNoOptionsKeepsReviewPlaceholder(): void {
    $schema = (new PropTranslator())->translate($this->field('form-select', 'Size'));
    $this->assertSame('string', $schema['type']);
    $this->assertSame([], $schema['enum']);
    $this->assertArrayHasKey('#requires_review', $schema);
  }

  /**
   * When Cohesion's model.settings.options is populated, we extract
   * the value list as the enum + label map as meta:enum and DO NOT
   * emit a review prompt (no manual operator work needed).
   */
  public function testFormSelectExtractsOptionsFromSettings(): void {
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
    $schema = (new PropTranslator())->translate($field);
    $this->assertSame(['', 'coh_large', 'coh_medium'], $schema['enum']);
    $this->assertSame([
      '' => 'Original',
      'coh_large' => 'Large (W1024)',
      'coh_medium' => 'Medium (W768)',
    ], $schema['meta:enum']);
    $this->assertArrayNotHasKey('#requires_review', $schema);
  }

  /**
   * Malformed option entries (missing value, non-array, etc.) are
   * skipped silently so a partial extraction doesn't crash. If
   * NOTHING extractable remains we fall back to the review prompt.
   */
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
    $schema = (new PropTranslator())->translate($field);
    $this->assertSame(['good'], $schema['enum']);
    $this->assertSame(['good' => 'Good'], $schema['meta:enum']);
  }

  public function testFormImageMarksRequiresReview(): void {
    $schema = (new PropTranslator())->translate($this->field('form-image', 'Image'));
    $this->assertSame('object', $schema['type']);
    $this->assertArrayHasKey('#requires_review', $schema);
  }

  public function testFormLinkProducesObjectWithUrlAndTitle(): void {
    $schema = (new PropTranslator())->translate($this->field('form-link', 'CTA'));
    $this->assertSame('object', $schema['type']);
    $this->assertSame(['url' => ['type' => 'string', 'format' => 'iri-reference'], 'title' => ['type' => 'string']], $schema['properties']);
  }

  public function testFormCheckboxToggleProducesBoolean(): void {
    $schema = (new PropTranslator())->translate($this->field('form-checkbox-toggle', 'Active'));
    $this->assertSame('boolean', $schema['type']);
  }

  public function testFormRangeSliderProducesNumber(): void {
    $schema = (new PropTranslator())->translate($this->field('form-range-slider', 'Opacity'));
    $this->assertSame('number', $schema['type']);
  }

  public function testFormEntityBrowserMarksForReview(): void {
    $schema = (new PropTranslator())->translate($this->field('form-entity-browser', 'Reference'));
    $this->assertSame('object', $schema['type']);
    $this->assertArrayHasKey('#requires_review', $schema);
  }

  /**
   * form-entity-reference is structurally identical to entity-browser
   * (entity reference under a different UI). Observed in real customer
   * data (sfp project).
   */
  public function testFormEntityReferenceMarksForReview(): void {
    $schema = (new PropTranslator())->translate($this->field('form-entity-reference', 'Linked content'));
    $this->assertSame('object', $schema['type']);
    $this->assertArrayHasKey('#requires_review', $schema);
  }

  /**
   * form-video-embed is the generalized form-youtube-embed (URL string).
   * Observed in real customer data (sfp project).
   */
  public function testFormVideoEmbedProducesStringProp(): void {
    $schema = (new PropTranslator())->translate($this->field('form-video-embed', 'Video'));
    $this->assertSame('string', $schema['type']);
  }

  public function testFormFieldRepeaterProducesArrayWithItems(): void {
    $schema = (new PropTranslator())->translate($this->field('form-field-repeater', 'Items'));
    $this->assertSame('array', $schema['type']);
    $this->assertSame(['type' => 'object'], $schema['items']);
  }

  public function testUnknownFormFieldFallsBackToStringPlaceholder(): void {
    $schema = (new PropTranslator())->translate($this->field('form-weird-custom-type', 'Mystery'));
    $this->assertSame('string', $schema['type']);
    $this->assertStringContainsString('form-weird-custom-type', $schema['#requires_review']);
  }

  public function testRequiredFieldGetsRequiredFlag(): void {
    $field = new NormalizedField(
      cohesionFieldUuid: 'x', machineName: 'x', title: 'X',
      formFieldUid: 'form-input', modelType: NULL, settings: [],
      required: TRUE, translate: FALSE, defaultValue: NULL, requiresReview: FALSE,
    );
    $schema = (new PropTranslator())->translate($field);
    $this->assertTrue($schema['required']);
  }

  private function field(string $uid, string $title): NormalizedField {
    return new NormalizedField(
      cohesionFieldUuid: 'uuid', machineName: 'mn', title: $title,
      formFieldUid: $uid, modelType: NULL, settings: [],
      required: FALSE, translate: FALSE, defaultValue: NULL, requiresReview: FALSE,
    );
  }

}
