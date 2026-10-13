<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Unit\Field;

use Drupal\content_graph\Field\FieldTypeClassifier;
use Drupal\Core\Field\FieldTypePluginManagerInterface;
use Drupal\Core\Field\Plugin\Field\FieldType\EntityReferenceItem;
use Drupal\entity_reference_revisions\Plugin\Field\FieldType\EntityReferenceRevisionsItem;
use Drupal\file\Plugin\Field\FieldType\FileItem;
use Drupal\image\Plugin\Field\FieldType\ImageItem;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests how FieldTypeClassifier maps field types to reference shapes.
 */
#[CoversClass(FieldTypeClassifier::class)]
#[Group('content_graph')]
final class FieldTypeClassifierTest extends UnitTestCase {

  /**
   * Standard Drupal field types resolve to their canonical shape.
   */
  public function testStandardFieldTypesClassifyCorrectly(): void {
    $classifier = $this->classifierWithDefinitions([
      'entity_reference' => EntityReferenceItem::class,
      'entity_reference_revisions' => EntityReferenceRevisionsItem::class,
      'file' => FileItem::class,
      'image' => ImageItem::class,
    ]);

    $this->assertSame('entity_reference', $classifier->classify('entity_reference'));
    $this->assertSame('entity_reference_revisions', $classifier->classify('entity_reference_revisions'));
    $this->assertSame('file', $classifier->classify('file'));
    $this->assertSame('image', $classifier->classify('image'));
  }

  /**
   * Classifies a custom type that inherits from a recognized base.
   *
   * Custom field types whose plugin classes inherit from a recognized
   * base resolve to the base's canonical type. This is the Site Studio
   * `cohesion_entity_reference_revisions` motivating case.
   */
  public function testCustomTypeInheritingErrIsClassified(): void {
    $classifier = $this->classifierWithDefinitions([
      'cohesion_entity_reference_revisions' => CustomErrSubclass::class,
    ]);
    $this->assertSame('entity_reference_revisions', $classifier->classify('cohesion_entity_reference_revisions'));
    $this->assertTrue($classifier->isReferenceLike('cohesion_entity_reference_revisions'));
  }

  /**
   * Classifies a custom type inheriting from plain entity_reference.
   *
   * A type inheriting from entity_reference (not -revisions) still
   * classifies, covering contrib types that wrap basic entity
   * reference.
   */
  public function testCustomTypeInheritingErIsClassified(): void {
    $classifier = $this->classifierWithDefinitions([
      'my_custom_ref' => CustomErSubclass::class,
    ]);
    $this->assertSame('entity_reference', $classifier->classify('my_custom_ref'));
  }

  /**
   * Scalar field types resolve to NULL.
   */
  public function testScalarTypesReturnNull(): void {
    $classifier = $this->classifierWithDefinitions([
      'string' => 'Drupal\Core\Field\Plugin\Field\FieldType\StringItem',
      'integer' => 'Drupal\Core\Field\Plugin\Field\FieldType\IntegerItem',
    ]);
    $this->assertNull($classifier->classify('string'));
    $this->assertNull($classifier->classify('integer'));
    $this->assertFalse($classifier->isReferenceLike('string'));
  }

  /**
   * Resolves an unknown field type ID to NULL.
   *
   * The caller treats a NULL result the same as a scalar, so the field
   * is not walked.
   */
  public function testUnknownTypeReturnsNull(): void {
    $manager = $this->createMock(FieldTypePluginManagerInterface::class);
    $manager->method('getDefinition')->willReturn(NULL);

    $classifier = new FieldTypeClassifier($manager);
    $this->assertNull($classifier->classify('does_not_exist'));
  }

  /**
   * Builds a classifier backed by the given field type definitions.
   *
   * @param array<string, string> $defs
   *   Map of field type id → class name.
   */
  private function classifierWithDefinitions(array $defs): FieldTypeClassifier {
    $manager = $this->createMock(FieldTypePluginManagerInterface::class);
    $manager->method('getDefinition')
      ->willReturnCallback(static function (string $id) use ($defs): ?array {
        return isset($defs[$id]) ? ['class' => $defs[$id]] : NULL;
      });
    return new FieldTypeClassifier($manager);
  }

}

/**
 * Stand-in for a custom field item class extending the revisions base.
 *
 * Extends EntityReferenceRevisionsItem and proxies for the
 * cohesion_entity_reference_revisions field type.
 */
final class CustomErrSubclass extends EntityReferenceRevisionsItem {
}

/**
 * Stand-in for a custom field item class extending the base reference.
 *
 * Extends EntityReferenceItem but not its -revisions specialization.
 */
final class CustomErSubclass extends EntityReferenceItem {
}
