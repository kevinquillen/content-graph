<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_canvas_migration\Unit\Scaffold;

use Drupal\content_graph_canvas_migration\Scaffold\CohesionComponentSchemaReader;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Drupal\content_graph_canvas_migration\Scaffold\CohesionComponentSchemaReader
 */
#[Group('content_graph_canvas_migration')]
final class CohesionComponentSchemaReaderTest extends TestCase {

  public function testEmptyJsonValuesProducesNoFieldsOrSlots(): void {
    $reader = new CohesionComponentSchemaReader();
    $result = $reader->read('cpt_empty', 'Empty', 'uuid', '');
    $this->assertSame([], $result->fields);
    $this->assertSame([], $result->slots);
    $this->assertSame('cpt_empty', $result->cohesionComponentId);
    $this->assertSame('cpt_empty', $result->targetMachineName);
  }

  public function testInvalidJsonReturnsEmptyResult(): void {
    $reader = new CohesionComponentSchemaReader();
    $result = $reader->read('cpt_x', 'X', 'uuid', 'not json');
    $this->assertSame([], $result->fields);
    $this->assertSame([], $result->slots);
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

}
