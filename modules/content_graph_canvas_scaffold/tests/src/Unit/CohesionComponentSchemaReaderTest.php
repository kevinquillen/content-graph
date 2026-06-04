<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_canvas_scaffold\Unit;

use Drupal\content_graph_canvas_scaffold\CohesionComponentSchemaReader;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Drupal\content_graph_canvas_scaffold\CohesionComponentSchemaReader
 */
#[Group('content_graph_canvas_scaffold')]
final class CohesionComponentSchemaReaderTest extends TestCase {

  /**
   * Components with empty json_values get a default `content` slot
   * injected so the resulting Canvas component is at least
   * addressable. Component-level note explains the injection so
   * the operator notices.
   */
  public function testEmptyJsonValuesInjectsDefaultContentSlot(): void {
    $reader = new CohesionComponentSchemaReader();
    $result = $reader->read('cpt_empty', 'Empty', 'uuid', '');
    $this->assertSame([], $result->fields);
    $this->assertCount(1, $result->slots);
    $this->assertSame('content', $result->slots[0]->machineName);
    $this->assertSame('_synthetic_content_slot', $result->slots[0]->cohesionDropzoneUuid);
    $this->assertNotEmpty($result->componentLevelNotes);
    $this->assertSame('cpt_empty', $result->cohesionComponentId);
    $this->assertSame('empty', $result->targetMachineName);
  }

  public function testInvalidJsonAlsoInjectsDefaultSlot(): void {
    $reader = new CohesionComponentSchemaReader();
    $result = $reader->read('cpt_x', 'X', 'uuid', 'not json');
    $this->assertSame([], $result->fields);
    $this->assertCount(1, $result->slots);
    $this->assertSame('content', $result->slots[0]->machineName);
  }

  /**
   * Empty components whose canvas tree references other Cohesion
   * components (wrapper around componentContent — e.g.
   * cpt_contact_form wrapping cpt_webform) get a Canvas-Pattern note.
   */
  public function testEmptyComponentWithCompositeRefsGetsPatternNote(): void {
    $json = json_encode([
      'canvas' => [
        ['uuid' => 'c1', 'componentId' => 'cpt_inner_thing', 'children' => []],
      ],
      'componentForm' => [],
      'model' => [],
    ], JSON_THROW_ON_ERROR);
    $reader = new CohesionComponentSchemaReader();
    $result = $reader->read('cpt_wrapper', 'Wrapper', 'uuid', $json);
    $this->assertSame([], $result->fields);
    $this->assertCount(1, $result->slots);
    $this->assertNotEmpty($result->componentLevelNotes);
    $this->assertStringContainsString('Canvas Pattern', $result->componentLevelNotes[0]);
    $this->assertNotNull($result->canvasDependencies);
    $this->assertSame(['cpt_inner_thing'], $result->canvasDependencies->cohesionComponentRefs);
  }

  /**
   * Empty components wrapping Drupal blocks get a Canvas-built-in-
   * block note and surface the block plugin id on the dependencies.
   */
  public function testEmptyComponentWithDrupalBlockGetsBlockNote(): void {
    $json = json_encode([
      'canvas' => [
        ['uid' => 'drupal-block', 'uuid' => 'block-uuid', 'children' => []],
      ],
      'componentForm' => [],
      'model' => [
        'block-uuid' => ['settings' => ['block' => 'customtestblock']],
      ],
    ], JSON_THROW_ON_ERROR);
    $reader = new CohesionComponentSchemaReader();
    $result = $reader->read('cpt_block_wrapper', 'Block', 'uuid', $json);
    $this->assertStringContainsString('canvas.component.block', $result->componentLevelNotes[0]);
    $this->assertStringContainsString('customtestblock', $result->componentLevelNotes[0]);
    $this->assertSame(['customtestblock'], $result->canvasDependencies->drupalBlockPluginIds);
  }

  /**
   * Empty components using custom Cohesion render elements get a
   * "manual porting required" note + custom UID surfaced.
   */
  public function testEmptyComponentWithCustomElementGetsPortingNote(): void {
    $json = json_encode([
      'canvas' => [
        ['uid' => 'dh_rawhtml_element', 'uuid' => 'x', 'children' => []],
      ],
      'componentForm' => [],
      'model' => [],
    ], JSON_THROW_ON_ERROR);
    $reader = new CohesionComponentSchemaReader();
    $result = $reader->read('cpt_custom', 'Custom', 'uuid', $json);
    $this->assertStringContainsString('NOT exportable', $result->componentLevelNotes[0]);
    $this->assertSame(['dh_rawhtml_element'], $result->canvasDependencies->customRenderElementUids);
  }

  /**
   * Empty components using only Cohesion built-in primitives get a
   * "consider CSS-only" note.
   */
  public function testEmptyComponentWithOnlyPrimitivesGetsPrimitiveNote(): void {
    $json = json_encode([
      'canvas' => [
        ['uid' => 'container', 'uuid' => 'c1', 'children' => [
          ['uid' => 'image', 'uuid' => 'i1', 'children' => []],
        ]],
      ],
      'componentForm' => [],
      'model' => [],
    ], JSON_THROW_ON_ERROR);
    $reader = new CohesionComponentSchemaReader();
    $result = $reader->read('cpt_purely_visual', 'Visual', 'uuid', $json);
    $this->assertStringContainsString('only built-in', $result->componentLevelNotes[0]);
    $this->assertTrue($result->canvasDependencies->hasOnlyPrimitives);
    $this->assertSame([], $result->canvasDependencies->customRenderElementUids);
    $this->assertSame([], $result->canvasDependencies->cohesionComponentRefs);
  }

  /**
   * Non-empty components also get dependencies analyzed so the
   * cross-component DEPENDENCIES.md report sees their refs too.
   */
  public function testCanvasDependenciesPopulatedForNonEmptyComponents(): void {
    $json = json_encode([
      'componentForm' => [
        ['type' => 'form-field', 'uid' => 'form-input', 'title' => 'Title', 'uuid' => 'f1'],
      ],
      'model' => [
        'f1' => ['settings' => ['machineName' => 'title']],
        'b1' => ['settings' => ['block' => 'myblock']],
      ],
      'canvas' => [
        ['uid' => 'container', 'uuid' => 'c1', 'children' => [
          ['uid' => 'drupal-block', 'uuid' => 'b1', 'children' => []],
        ]],
      ],
    ], JSON_THROW_ON_ERROR);
    $reader = new CohesionComponentSchemaReader();
    $result = $reader->read('cpt_x', 'X', 'uuid', $json);
    $this->assertCount(1, $result->fields);
    $this->assertSame(['myblock'], $result->canvasDependencies->drupalBlockPluginIds);
    // Non-empty component: no synthetic content slot.
    $this->assertSame([], $result->slots);
    // Non-empty component: no component-level note injected.
    $this->assertSame([], $result->componentLevelNotes);
  }

  /**
   * Form-field at the root with valid model settings — extracts
   * machineName, formFieldUid, modelType from the right places.
   */
  public function testSingleFormFieldExtractsMachineNameAndType(): void {
    $json = json_encode([
      'componentForm' => [
        [
          'type' => 'form-field',
          'uid' => 'form-input',
          'title' => 'Heading',
          'uuid' => 'field-uuid-1',
          'translate' => TRUE,
        ],
      ],
      'model' => [
        'field-uuid-1' => [
          'settings' => [
            'type' => 'cohTextInput',
            'machineName' => 'heading',
            'required' => TRUE,
          ],
          'model' => ['value' => 'Default Heading'],
        ],
      ],
    ], JSON_THROW_ON_ERROR);

    $reader = new CohesionComponentSchemaReader();
    $result = $reader->read('cpt_test', 'Test', 'uuid', $json);

    $this->assertCount(1, $result->fields);
    $field = $result->fields[0];
    $this->assertSame('field-uuid-1', $field->cohesionFieldUuid);
    $this->assertSame('heading', $field->machineName);
    $this->assertSame('Heading', $field->title);
    $this->assertSame('form-input', $field->formFieldUid);
    $this->assertSame('cohTextInput', $field->modelType);
    $this->assertTrue($field->required);
    $this->assertTrue($field->translate);
    $this->assertSame('Default Heading', $field->defaultValue);
    $this->assertFalse($field->requiresReview);
  }

  /**
   * form-field without machineName in settings gets a fallback name
   * and the requiresReview flag set.
   */
  public function testFormFieldWithoutMachineNameFlagsForReview(): void {
    $json = json_encode([
      'componentForm' => [
        [
          'type' => 'form-field',
          'uid' => 'form-input',
          'title' => 'Unnamed',
          'uuid' => 'abcd1234-aaaa-bbbb-cccc-dddddddddddd',
        ],
      ],
      'model' => [],
    ], JSON_THROW_ON_ERROR);

    $reader = new CohesionComponentSchemaReader();
    $result = $reader->read('cpt_test', 'Test', 'uuid', $json);

    $this->assertCount(1, $result->fields);
    $this->assertSame('field_abcd1234', $result->fields[0]->machineName);
    $this->assertTrue($result->fields[0]->requiresReview);
  }

  /**
   * Container types (form-section, form-tab-*, form-accordion) are
   * traversed but produce no fields themselves.
   */
  public function testContainersAreTraversedButNotEmitted(): void {
    $json = json_encode([
      'componentForm' => [
        [
          'type' => 'form-container',
          'uid' => 'form-tab-container',
          'uuid' => 'tab-container-uuid',
          'children' => [
            [
              'type' => 'form-container',
              'uid' => 'form-tab-item',
              'uuid' => 'tab-item-uuid',
              'children' => [
                [
                  'type' => 'form-container',
                  'uid' => 'form-section',
                  'uuid' => 'section-uuid',
                  'children' => [
                    [
                      'type' => 'form-field',
                      'uid' => 'form-input',
                      'title' => 'Deep',
                      'uuid' => 'deep-field-uuid',
                    ],
                  ],
                ],
              ],
            ],
          ],
        ],
      ],
      'model' => [
        'deep-field-uuid' => ['settings' => ['machineName' => 'deep']],
      ],
    ], JSON_THROW_ON_ERROR);

    $reader = new CohesionComponentSchemaReader();
    $result = $reader->read('cpt_nested', 'Nested', 'uuid', $json);

    $this->assertCount(1, $result->fields);
    $this->assertSame('deep', $result->fields[0]->machineName);
  }

  /**
   * form-helptext is dropped — it's informational, not a prop.
   */
  public function testHelptextIsDropped(): void {
    $json = json_encode([
      'componentForm' => [
        ['type' => 'form-field', 'uid' => 'form-helptext', 'title' => 'Help', 'uuid' => 'help-uuid'],
        ['type' => 'form-field', 'uid' => 'form-input', 'title' => 'Real', 'uuid' => 'real-uuid'],
      ],
      'model' => [
        'real-uuid' => ['settings' => ['machineName' => 'real']],
      ],
    ], JSON_THROW_ON_ERROR);

    $reader = new CohesionComponentSchemaReader();
    $result = $reader->read('cpt_x', 'X', 'uuid', $json);

    $this->assertCount(1, $result->fields);
    $this->assertSame('real', $result->fields[0]->machineName);
  }

  /**
   * Dropzone in canvas tree becomes a slot. Single dropzone gets
   * the default name 'content'.
   */
  public function testSingleDropzoneBecomesContentSlot(): void {
    $json = json_encode([
      'canvas' => [
        [
          'type' => 'container',
          'uid' => 'container',
          'uuid' => 'container-uuid',
          'children' => [
            [
              'type' => 'item',
              'uid' => 'component-drop-zone-placeholder',
              'title' => 'Drop here',
              'uuid' => 'dz-uuid',
              'children' => [],
            ],
          ],
        ],
      ],
    ], JSON_THROW_ON_ERROR);

    $reader = new CohesionComponentSchemaReader();
    $result = $reader->read('cpt_layout', 'Layout', 'uuid', $json);

    $this->assertCount(1, $result->slots);
    $this->assertSame('content', $result->slots[0]->machineName);
    $this->assertSame('dz-uuid', $result->slots[0]->cohesionDropzoneUuid);
  }

  /**
   * Multiple dropzones get distinct machine names derived from
   * their titles.
   */
  public function testMultipleDropzonesGetSanitizedNamesFromTitles(): void {
    $json = json_encode([
      'canvas' => [
        [
          'type' => 'container',
          'uid' => 'container',
          'uuid' => 'container-uuid',
          'children' => [
            ['type' => 'item', 'uid' => 'component-drop-zone-placeholder', 'title' => 'Header content', 'uuid' => 'dz-1'],
            ['type' => 'item', 'uid' => 'component-drop-zone-placeholder', 'title' => 'Footer content', 'uuid' => 'dz-2'],
          ],
        ],
      ],
    ], JSON_THROW_ON_ERROR);

    $reader = new CohesionComponentSchemaReader();
    $result = $reader->read('cpt_multi', 'Multi', 'uuid', $json);

    $this->assertCount(2, $result->slots);
    $this->assertSame('header_content', $result->slots[0]->machineName);
    $this->assertSame('footer_content', $result->slots[1]->machineName);
  }

  /**
   * sanitizedPropName replaces hyphens with underscores so the
   * Cohesion-style 'image-size' becomes JSX-friendly 'image_size'.
   */
  public function testPropNameSanitizationReplacesHyphensWithUnderscores(): void {
    $json = json_encode([
      'componentForm' => [
        ['type' => 'form-field', 'uid' => 'form-select', 'title' => 'Image size', 'uuid' => 'size-uuid'],
      ],
      'model' => [
        'size-uuid' => ['settings' => ['machineName' => 'image-size']],
      ],
    ], JSON_THROW_ON_ERROR);

    $reader = new CohesionComponentSchemaReader();
    $result = $reader->read('cpt_x', 'X', 'uuid', $json);

    $this->assertSame('image-size', $result->fields[0]->machineName);
    $this->assertSame('image_size', $result->fields[0]->sanitizedPropName());
  }

  /**
   * Default behavior strips `cpt_` from the targetMachineName so
   * destination code doesn't carry Cohesion's prefix.
   */
  public function testCptPrefixStrippedByDefault(): void {
    $reader = new CohesionComponentSchemaReader();
    $result = $reader->read('cpt_image', 'Image', 'uuid', '');
    $this->assertSame('image', $result->targetMachineName);
    // Source id is preserved unchanged for mapping config lookup.
    $this->assertSame('cpt_image', $result->cohesionComponentId);
  }

  /**
   * Operator can pass empty prefix to keep the original id.
   */
  public function testStripPrefixCanBeDisabled(): void {
    $reader = new CohesionComponentSchemaReader();
    $result = $reader->read('cpt_image', 'Image', 'uuid', '', '');
    $this->assertSame('cpt_image', $result->targetMachineName);
  }

  /**
   * Components whose id would start with a digit after stripping
   * (e.g. cpt_50_50_container) preserve the original id — keeps
   * the result a valid JSX/SDC identifier.
   */
  public function testStripIsSkippedWhenResultWouldStartWithDigit(): void {
    $reader = new CohesionComponentSchemaReader();
    $result = $reader->read('cpt_50_50_container', '50/50 Container', 'uuid', '');
    $this->assertSame('cpt_50_50_container', $result->targetMachineName);
  }

  /**
   * Stripping respects the configured prefix. A custom prefix
   * (e.g. for partner code conventions) strips that one instead.
   */
  public function testCustomStripPrefixWorks(): void {
    $reader = new CohesionComponentSchemaReader();
    $result = $reader->read('acme_widget', 'Widget', 'uuid', '', 'acme_');
    $this->assertSame('widget', $result->targetMachineName);
  }

  /**
   * Non-cpt-prefixed ids are unchanged.
   */
  public function testIdWithoutPrefixIsPreserved(): void {
    $reader = new CohesionComponentSchemaReader();
    $result = $reader->read('my_custom_thing', 'Thing', 'uuid', '');
    $this->assertSame('my_custom_thing', $result->targetMachineName);
  }

}
