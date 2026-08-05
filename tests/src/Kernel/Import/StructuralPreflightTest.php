<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Import;

use Drupal\content_graph\Import\StructuralPreflightInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests StructuralPreflight against synthetic requires blocks.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class StructuralPreflightTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'field',
    'filter',
    'node',
    'system',
    'text',
    'user',
  ];

  /**
   * The structural preflight service under test.
   */
  private StructuralPreflightInterface $preflight;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['field', 'filter', 'node', 'system']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    FieldStorageConfig::create([
      'entity_type' => 'node',
      'field_name' => 'field_subtitle',
      'type' => 'string',
    ])->save();
    FieldConfig::create([
      'entity_type' => 'node',
      'bundle' => 'article',
      'field_name' => 'field_subtitle',
      'label' => 'Subtitle',
    ])->save();
    $this->preflight = $this->container->get(StructuralPreflightInterface::class);
  }

  /**
   * A requires block that matches the site exactly must pass.
   */
  public function testMatchingRequiresBlockPasses(): void {
    $result = $this->preflight->check([
      'modules' => ['node', 'user', 'field', 'text'],
      'bundles' => [
        ['entity_type' => 'node', 'bundle' => 'article'],
      ],
      'fields' => [
        ['entity_type' => 'node', 'bundle' => 'article', 'field' => 'field_subtitle', 'type' => 'string'],
      ],
    ]);
    $this->assertTrue($result['passed'], 'Findings should be empty: ' . implode(' | ', array_column($result['findings'], 'message')));
  }

  /**
   * Reports every gap category in a single pass.
   *
   * Each gap category produces a distinct finding code, and all
   * categories report in one pass instead of bailing on the first
   * failure.
   */
  public function testAllGapCategoriesAreReportedInOnePass(): void {
    $result = $this->preflight->check([
      'modules' => ['node', 'paragraphs_imaginary'],
      'bundles' => [
        ['entity_type' => 'node', 'bundle' => 'article'],
        ['entity_type' => 'node', 'bundle' => 'imaginary_bundle'],
      ],
      'fields' => [
        ['entity_type' => 'node', 'bundle' => 'article', 'field' => 'field_subtitle', 'type' => 'integer'],
        ['entity_type' => 'node', 'bundle' => 'article', 'field' => 'field_does_not_exist', 'type' => 'string'],
      ],
    ]);
    $this->assertFalse($result['passed']);
    $codes = array_column($result['findings'], 'code');
    $this->assertContains('missing_module', $codes);
    $this->assertContains('missing_bundle', $codes);
    $this->assertContains('field_type_mismatch', $codes);
    $this->assertContains('missing_field', $codes);
  }

  /**
   * Missing module is reported with the offending module name.
   */
  public function testMissingModuleFindingNamesTheModule(): void {
    $result = $this->preflight->check([
      'modules' => ['nonexistent_module_xyz'],
      'bundles' => [],
      'fields' => [],
    ]);
    $this->assertFalse($result['passed']);
    $this->assertSame('missing_module', $result['findings'][0]['code']);
    $this->assertSame('nonexistent_module_xyz', $result['findings'][0]['name']);
  }

  /**
   * A missing trash field says how to fix it, not just what is absent.
   *
   * This is the mismatch operators actually hit: deletion promotes as
   * trash state, so a source with Trash enabled for an entity type
   * packages a `deleted` value that a target without it cannot store.
   * Blocking is right; sending the operator off to create a field called
   * "deleted" is not, when the fix is a line of trash.settings.
   */
  public function testMissingTrashFieldExplainsTheRealFix(): void {
    $result = $this->preflight->check([
      'modules' => [],
      'bundles' => [],
      'fields' => [
        ['entity_type' => 'node', 'bundle' => 'article', 'field' => 'deleted', 'type' => 'timestamp'],
      ],
    ]);

    $this->assertFalse($result['passed']);
    $this->assertSame('missing_field', $result['findings'][0]['code']);
    $this->assertStringContainsString('Trash', $result['findings'][0]['message']);
    $this->assertStringContainsString(
      'trash module',
      $result['findings'][0]['message'],
      'With Trash absent, the remedy is to install it.',
    );
  }

  /**
   * With Trash installed, the remedy is its settings rather than itself.
   *
   * The likelier of the two shapes: both sites run Trash, the source has
   * the entity type enabled and the target does not, so the field exists
   * on one and not the other. Telling that operator to install a module
   * they already have would send them the wrong way.
   */
  public function testMissingTrashFieldPointsAtSettingsWhenTrashIsInstalled(): void {
    $this->enableModules(['trash']);

    $result = $this->container->get(StructuralPreflightInterface::class)->check([
      'modules' => [],
      'bundles' => [],
      'fields' => [
        ['entity_type' => 'node', 'bundle' => 'article', 'field' => 'deleted', 'type' => 'timestamp'],
      ],
    ]);

    $this->assertFalse($result['passed']);
    $this->assertStringContainsString('trash.settings enabled_entity_types', $result['findings'][0]['message']);
    $this->assertStringNotContainsString('Install the trash module', $result['findings'][0]['message']);
  }

  /**
   * A site's own field named "deleted" gets no misleading trash advice.
   *
   * The special case is recognised by name and type together, because
   * "deleted" is an ordinary enough field name that matching on it alone
   * would hand out irrelevant instructions.
   */
  public function testUnrelatedDeletedFieldGetsTheGenericMessage(): void {
    $result = $this->preflight->check([
      'modules' => [],
      'bundles' => [],
      'fields' => [
        ['entity_type' => 'node', 'bundle' => 'article', 'field' => 'deleted', 'type' => 'boolean'],
      ],
    ]);

    $this->assertFalse($result['passed']);
    $this->assertStringNotContainsString('Trash', $result['findings'][0]['message']);
  }

}
