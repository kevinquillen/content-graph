<?php

declare(strict_types=1);

namespace Drupal\content_graph_site_studio\Rehydrator;

use Drupal\content_graph\Import\EntityMatcherInterface;
use Drupal\content_graph\Import\FieldRehydratorInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableInterface;

/**
 * Rehydrates `cohesion_entity_reference_revisions` field values.
 *
 * Cohesion's `cohesion_entity_reference_revisions` field type
 * extends `entity_reference_revisions` (verified by class
 * inheritance: CohesionEntityReferenceRevisionsItem extends
 * EntityReferenceRevisionsItem). The wire format is identical;
 * only the field type ID differs.
 *
 * We duplicate the ~30 lines of resolution logic here rather than
 * subclass or cross-depend on the paragraphs submodule — keeps the
 * site_studio submodule independently installable for sites that
 * use Cohesion but not Paragraphs (a real customer pattern).
 *
 * Same parent-pointer story as Paragraphs: ERR's postSave() handles
 * the parent_type/parent_id/parent_field_name rebinding when the
 * host saves with the rewritten target_id, so this rehydrator
 * doesn't touch those columns directly.
 */
final readonly class CohesionEntityReferenceRevisionsRehydrator implements FieldRehydratorInterface {

  public function __construct(
    private EntityMatcherInterface $matcher,
    private EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function supportsFieldType(string $fieldType): bool {
    return $fieldType === 'cohesion_entity_reference_revisions';
  }

  /**
   * {@inheritdoc}
   */
  public function rehydrate(string $fieldName, array $packagedValues): array {
    $values = [];
    $warnings = [];
    foreach ($packagedValues as $delta => $item) {
      $resolved = $this->resolveItem($fieldName, (int) $delta, $item, $warnings);
      if ($resolved !== NULL) {
        $values[] = $resolved;
      }
    }
    return ['values' => $values, 'warnings' => $warnings];
  }

  /**
   * Translates one packaged item to a Drupal field value.
   *
   * @param string $fieldName
   *   Machine name of the field being rehydrated.
   * @param int $delta
   *   Delta of the item within the field.
   * @param array $item
   *   Packaged field-item value keyed by property name.
   * @param list<string> $warnings
   *   Mutable list that accumulates human-readable warnings.
   *
   * @return array|null
   *   The resolved field value, or NULL when the item is dropped.
   */
  private function resolveItem(string $fieldName, int $delta, array $item, array &$warnings): ?array {
    $targetType = (string) ($item['target_entity_type'] ?? 'cohesion_layout');
    $targetUuid = (string) ($item['target_uuid'] ?? '');
    if ($targetUuid === '') {
      $warnings[] = sprintf(
        'Field %s delta %d: cohesion_entity_reference_revisions item has no target_uuid; dropped.',
        $fieldName,
        $delta,
      );
      return NULL;
    }
    $target = $this->matcher->match($targetType, $targetUuid);
    if ($target === NULL) {
      $warnings[] = sprintf(
        'Field %s delta %d: target %s:%s could not be resolved on the target site; reference dropped.',
        $fieldName,
        $delta,
        $targetType,
        $targetUuid,
      );
      return NULL;
    }
    $resolved = ['target_id' => $target->id()];
    if ($target instanceof RevisionableInterface && $target->getEntityType()->isRevisionable()) {
      $revisionId = $target->getRevisionId();
      if ($revisionId !== NULL) {
        $resolved['target_revision_id'] = $revisionId;
      }
    }
    return $resolved;
  }

}
