<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Unit\Inventory;

use Drupal\content_graph\Inventory\ComponentPlacements;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that component placements are read by structure, not by pattern.
 *
 * The inventory used to count `"componentId":"..."` and
 * `"component_id":"..."` matches in the serialized JSON. These cases are
 * the ways that went wrong: text that merely contains the key, IDs the
 * pattern did not allow, placements nested below the top level, and
 * output a JSON column reformats.
 */
#[CoversClass(ComponentPlacements::class)]
#[Group('content_graph')]
final class ComponentPlacementsTest extends UnitTestCase {

  /**
   * Every placement in the canvas tree counts, at any depth.
   */
  public function testSiteStudioPlacementsAreFoundAtEveryDepth(): void {
    $jsonValues = json_encode([
      'canvas' => [
        [
          'uuid' => 'a',
          'type' => 'container',
          'children' => [
            ['uuid' => 'b', 'componentId' => 'cpt_hero'],
            [
              'uuid' => 'c',
              'componentId' => 'cpt_columns',
              'children' => [
                ['uuid' => 'd', 'componentId' => 'cpt_hero'],
              ],
            ],
          ],
        ],
      ],
    ], JSON_THROW_ON_ERROR);

    $this->assertSame(['cpt_hero', 'cpt_columns', 'cpt_hero'], ComponentPlacements::fromSiteStudioJsonValues($jsonValues));
  }

  /**
   * Only the canvas tree holds placements.
   *
   * The model and mapper are keyed by placement and can carry the same
   * key name as data. The old pattern counted those as placements. Text
   * that quotes the key is checked too, for good measure.
   */
  public function testOnlyTheSiteStudioCanvasHoldsPlacements(): void {
    $jsonValues = json_encode([
      'canvas' => [
        ['uuid' => 'b', 'componentId' => 'cpt_text'],
      ],
      'model' => [
        'b' => [
          'body' => 'Paste {"componentId":"cpt_hero"} into the editor to place a hero.',
          'settings' => ['componentId' => 'cpt_ghost'],
        ],
      ],
      'mapper' => ['b' => ['componentId' => 'cpt_ghost']],
    ], JSON_THROW_ON_ERROR);

    $this->assertSame(['cpt_text'], ComponentPlacements::fromSiteStudioJsonValues($jsonValues));
  }

  /**
   * IDs are taken as stored, whatever their shape.
   *
   * The old pattern accepted only a letter followed by lowercase letters,
   * digits and underscores. An ID outside that, such as a code-defined
   * custom component's, was silently dropped, so its component was
   * reported as unused and a missing one was not flagged.
   */
  public function testSiteStudioIdsOfAnyShapeAreCounted(): void {
    $jsonValues = json_encode([
      'canvas' => [
        ['uuid' => 'a', 'componentId' => '5f3a9c-hero'],
        ['uuid' => 'b', 'componentId' => 'cpt-two-col'],
      ],
    ], JSON_THROW_ON_ERROR);

    $this->assertSame(['5f3a9c-hero', 'cpt-two-col'], ComponentPlacements::fromSiteStudioJsonValues($jsonValues));
  }

  /**
   * Values that are not a canvas give no placements rather than an error.
   */
  public function testSiteStudioValuesWithoutCanvasGiveNothing(): void {
    $this->assertSame([], ComponentPlacements::fromSiteStudioJsonValues('not json'));
    $this->assertSame([], ComponentPlacements::fromSiteStudioJsonValues('{"model": {}}'));
    $this->assertSame([], ComponentPlacements::fromSiteStudioJsonValues('{"canvas": "flat"}'));
  }

  /**
   * Each item of every component tree field is a placement.
   *
   * Includes a second tree field and items in slots. A non-tree field
   * whose structured value has a component_id key is data, and the old
   * pattern, which matched the key anywhere in the document, counted it.
   */
  public function testCanvasPlacementsComeFromComponentTreeFieldsOnly(): void {
    $document = [
      'entityType' => 'node',
      'fields' => [
        'components' => [
          'type' => 'component_tree',
          'values' => [
            ['uuid' => '1', 'component_id' => 'sdc.theme.hero', 'component_version' => 'aaa'],
            [
              'uuid' => '2',
              'component_id' => 'sdc.theme.card',
              'component_version' => 'bbb',
              'parent_uuid' => '1',
              'slot' => 'content',
            ],
          ],
        ],
        'field_sidebar' => [
          'type' => 'component_tree',
          'values' => [
            ['uuid' => '3', 'component_id' => 'sdc.theme.card', 'component_version' => 'ccc'],
          ],
        ],
        'field_settings' => [
          'type' => 'map',
          'values' => [['component_id' => 'sdc.theme.ghost']],
        ],
      ],
    ];

    $this->assertSame([
      ['component_id' => 'sdc.theme.hero', 'component_version' => 'aaa'],
      ['component_id' => 'sdc.theme.card', 'component_version' => 'bbb'],
      ['component_id' => 'sdc.theme.card', 'component_version' => 'ccc'],
    ], ComponentPlacements::fromCanvasDocument($document));
  }

  /**
   * An input value quoting the key is not a placement.
   *
   * A tree item's inputs are stored as a JSON string, so a prop whose text
   * contains the key is escaped inside the document. Only the item counts.
   */
  public function testCanvasInputsMentioningTheKeyAreNotPlacements(): void {
    $document = [
      'fields' => [
        'components' => [
          'type' => 'component_tree',
          'values' => [
            [
              'uuid' => '1',
              'component_id' => 'sdc.theme.text',
              'component_version' => 'aaa',
              'inputs' => json_encode(['text' => '{"component_id": "sdc.theme.ghost"}'], JSON_THROW_ON_ERROR),
            ],
          ],
        ],
      ],
    ];

    $this->assertSame([['component_id' => 'sdc.theme.text', 'component_version' => 'aaa']], ComponentPlacements::fromCanvasDocument($document));
  }

  /**
   * The same data reads the same however the database formats it.
   *
   * A JSON column hands back its own formatting: MySQL adds spaces and
   * PostgreSQL reorders keys. Reading the structure is indifferent to
   * both, where a pattern over the text is only as good as its guess
   * about the formatting.
   */
  public function testFormattingDoesNotChangeThePlacements(): void {
    $compact = '{"canvas":[{"uuid":"a","componentId":"cpt_hero","children":[{"componentId":"cpt_card","uuid":"b"}]}]}';
    $reformatted = json_encode(json_decode($compact, TRUE), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

    $this->assertSame(
      ComponentPlacements::fromSiteStudioJsonValues($compact),
      ComponentPlacements::fromSiteStudioJsonValues($reformatted),
    );
    $this->assertSame(['cpt_hero', 'cpt_card'], ComponentPlacements::fromSiteStudioJsonValues($reformatted));
  }

}
