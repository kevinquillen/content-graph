<?php

declare(strict_types=1);

namespace Drupal\content_graph_custom_field_test\Plugin\Field\FieldType;

use Drupal\Core\Field\Attribute\FieldType;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\entity_reference_revisions\Plugin\Field\FieldType\EntityReferenceRevisionsItem;

/**
 * Test field type proxying for cohesion_entity_reference_revisions.
 *
 * Extends EntityReferenceRevisionsItem with a different plugin ID. The
 * walker SHOULD recognize this as a reference-shaped field via class
 * inheritance and emit edges. If the implementation regresses to a
 * hardcoded string list, the kernel test using this field type will
 * fail loudly.
 */
#[FieldType(
  id: 'cgcf_test_err_ref',
  label: new TranslatableMarkup('Custom ERR reference (test)'),
  description: new TranslatableMarkup('Test field type extending entity_reference_revisions with a distinct plugin ID.'),
  category: 'reference',
  default_widget: 'entity_reference_paragraphs',
  default_formatter: 'entity_reference_revisions_entity_view',
  list_class: '\Drupal\entity_reference_revisions\EntityReferenceRevisionsFieldItemList',
)]
final class CustomErrFieldItem extends EntityReferenceRevisionsItem {
}
