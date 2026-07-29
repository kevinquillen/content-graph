<?php

declare(strict_types=1);

namespace Drupal\content_graph\Field;

use Drupal\Core\Field\FieldTypePluginManagerInterface;
use Drupal\Core\Field\Plugin\Field\FieldType\EntityReferenceItem;
use Drupal\entity_reference_revisions\Plugin\Field\FieldType\EntityReferenceRevisionsItem;
use Drupal\file\Plugin\Field\FieldType\FileItem;
use Drupal\image\Plugin\Field\FieldType\ImageItem;

/**
 * Classifies a field type ID into the canonical reference shape it inherits.
 *
 * The shape is one of entity_reference, entity_reference_revisions, file, or
 * image, or NULL when the field is not reference-like.
 *
 * Why this exists:
 *
 * The graph indexer + edge walker need to know "is this field a reference?"
 * across an open set of field type plugins. The cheap implementation —
 * string match against a hardcoded list — silently drops every CUSTOM
 * field type a contrib or custom module declares that extends an Entity-
 * Reference base class. Site Studio's `cohesion_entity_reference_revisions`
 * is the canonical example: it extends `EntityReferenceRevisionsItem`,
 * stores the same `target_id` / `target_revision_id`, but its plugin ID
 * doesn't match the string `entity_reference_revisions`. The hardcoded
 * walker skipped it entirely; nodes never emitted edges to their
 * cohesion_layout, and dispatching the node to staging didn't include
 * the layout.
 *
 * The classifier inspects the field type plugin's declared `class` and
 * walks the inheritance chain. ANY class extending `EntityReferenceItem`
 * (or one of its subclasses — `FileItem`, `ImageItem`,
 * `EntityReferenceRevisionsItem`) gets classified as the most-specific
 * canonical type it inherits from. Walkers can route on the canonical
 * type and forget about plugin-ID variance.
 *
 * This is more robust than a registry pattern: ANY contrib module that
 * extends Drupal's base item classes gets walked automatically, with no
 * coordination needed. Modules that invent their own field storage
 * (custom item class without inheriting a recognized base) are still
 * skipped — they need a different integration path anyway (a custom
 * ContentGraphProvider plugin).
 */
final readonly class FieldTypeClassifier {

  public function __construct(
    private FieldTypePluginManagerInterface $fieldTypeManager,
  ) {
  }

  /**
   * Returns the canonical reference shape for a field type ID.
   *
   * Returns NULL when the field is not reference-like. Order of checks
   * matters: image extends file extends entity_reference, so we test the
   * most specific class first.
   *
   * @return 'image'|'file'|'entity_reference_revisions'|'entity_reference'|null
   *   The most specific canonical reference shape, or NULL when the field
   *   type is not reference-like.
   */
  public function classify(string $fieldType): ?string {
    $class = $this->itemClass($fieldType);
    if ($class === '') {
      return NULL;
    }
    if (is_a($class, ImageItem::class, TRUE)) {
      return 'image';
    }
    if (is_a($class, FileItem::class, TRUE)) {
      return 'file';
    }
    if (is_a($class, EntityReferenceRevisionsItem::class, TRUE)) {
      return 'entity_reference_revisions';
    }
    if (is_a($class, EntityReferenceItem::class, TRUE)) {
      return 'entity_reference';
    }
    return NULL;
  }

  /**
   * Returns TRUE when the field type is any reference-like shape.
   */
  public function isReferenceLike(string $fieldType): bool {
    return $this->classify($fieldType) !== NULL;
  }

  /**
   * Looks up the field item class declared by the type plugin.
   *
   * Returns empty string when the plugin isn't installed — keeps callers
   * from having to handle missing plugins separately; they just see "not
   * reference-like" and skip.
   */
  private function itemClass(string $fieldType): string {
    $def = $this->fieldTypeManager->getDefinition($fieldType, FALSE);
    if (!is_array($def)) {
      return '';
    }
    return (string) ($def['class'] ?? '');
  }

}
