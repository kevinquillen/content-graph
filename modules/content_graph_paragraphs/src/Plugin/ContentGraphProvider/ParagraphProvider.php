<?php

declare(strict_types=1);

namespace Drupal\content_graph_paragraphs\Plugin\ContentGraphProvider;

use Drupal\content_graph\Attribute\ContentGraphProvider;
use Drupal\content_graph\Plugin\ContentGraphProvider\DefaultEntityProvider;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Provides graph support for `paragraph` entities.
 *
 * Paragraphs are content entities whose lifecycle is owned by a host
 * (a node, another paragraph, etc.) via an
 * `entity_reference_revisions` field. The provider:
 *
 * - **Edge discovery**: delegates to the default provider so any
 *   entity_reference / file / image / link / ERR field on the
 *   paragraph itself contributes outgoing edges to the graph
 *   (recursively — a nested paragraph's references appear in the
 *   closure walk).
 * - **Package serialization**: strips the `parent_id` column from
 *   the packaged payload because the host's local ID doesn't
 *   transfer between sites. `parent_type` and `parent_field_name`
 *   stay; they're stable across sites and act as hints for
 *   downstream tooling. The actual parent re-binding on import is
 *   handled by entity_reference_revisions' own `postSave()` when
 *   the host saves its ERR field with the new local target_id
 *   (Option B in the design plan — leverages the contrib module's
 *   built-in behavior).
 * - **Hash**: default (NULL → hash all fields). Paragraphs don't
 *   have volatile fields like users' login timestamps, so the
 *   default hashing is correct.
 */
#[ContentGraphProvider(
  id: 'paragraph',
  label: new TranslatableMarkup('Paragraph provider'),
  priority: 40,
)]
final class ParagraphProvider extends DefaultEntityProvider {

  /**
   * Fields stripped from the packaged payload.
   *
   * - `parent_id` is the host's local ID — meaningless on the
   *   target site. ERR's postSave() will set the correct value
   *   when the host saves its paragraph field after import.
   * - The Paragraphs module's own `behavior_settings` aren't
   *   stripped — they're per-paragraph config (collapsed state,
   *   plugin config, etc.) that ought to round-trip.
   */
  private const STRIPPED_PACKAGE_FIELDS = [
    'parent_id',
  ];

  /**
   * {@inheritdoc}
   */
  public function supports(EntityInterface $entity): bool {
    return $entity instanceof ContentEntityInterface
      && $entity->getEntityTypeId() === 'paragraph';
  }

  /**
   * {@inheritdoc}
   */
  public function serializeForPackage(EntityInterface $entity): array {
    $payload = parent::serializeForPackage($entity);
    if ($payload === []) {
      return $payload;
    }
    foreach (self::STRIPPED_PACKAGE_FIELDS as $field) {
      unset($payload['fields'][$field]);
    }
    return $payload;
  }

}
