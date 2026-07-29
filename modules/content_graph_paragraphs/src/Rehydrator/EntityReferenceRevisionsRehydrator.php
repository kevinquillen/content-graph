<?php

declare(strict_types=1);

namespace Drupal\content_graph_paragraphs\Rehydrator;

use Drupal\content_graph\Import\EntityMatcherInterface;
use Drupal\content_graph\Import\FieldRehydratorInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableInterface;

/**
 * Rehydrates `entity_reference_revisions` field values on import.
 *
 * The package format stores ERR items as
 *   ['target_uuid' => '…', 'target_revision_uuid' => '…' | NULL,
 *    'target_entity_type' => 'paragraph']
 * so they're portable between sites. This rehydrator translates each
 * item back to the runtime shape Drupal's field setter expects:
 *   ['target_id' => $localId, 'target_revision_id' => $localRevisionId]
 * by looking up the local entity via the EntityMatcher (uuid lookup)
 * and the latest local revision via the entity type's storage.
 *
 * Topological apply order ensures the referenced paragraph entity
 * already exists by the time this runs — the import applier handles
 * paragraphs before their hosts because the closure walker recorded
 * the host → paragraph edges.
 *
 * The rehydrator doesn't touch the paragraph's `parent_*` columns
 * directly — that's `entity_reference_revisions`' own
 * `EntityReferenceRevisionsItem::postSave()` job. When the host
 * saves with the rewritten field values, ERR re-sets parent_type,
 * parent_id, and parent_field_name on each referenced paragraph
 * automatically (Option B in the design plan).
 *
 * Failure modes:
 * - **Referenced UUID not found on target.** Item dropped with a
 *   warning. Better than landing a NULL target_id which Drupal would
 *   render as a broken paragraph reference.
 * - **Non-revisionable target entity.** Uses target_id only (no
 *   revision_id). ERR's field setter handles this gracefully.
 * - **Non-paragraph target type** (the ERR field could in principle
 *   reference any revisionable entity). Same matcher lookup — works
 *   identically. The class is named after Paragraphs because that's
 *   the common case, but the rehydration logic is field-type-
 *   driven, not entity-type-driven.
 */
final readonly class EntityReferenceRevisionsRehydrator implements FieldRehydratorInterface {

  public function __construct(
    private EntityMatcherInterface $matcher,
    private EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function supportsFieldType(string $fieldType): bool {
    return $fieldType === 'entity_reference_revisions';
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
   * Translates one packaged ERR item to a Drupal field item array.
   *
   * @param string $fieldName
   *   The machine name of the field the item belongs to.
   * @param int $delta
   *   The item's delta within the field.
   * @param array $item
   *   The packaged ERR item, keyed by target_entity_type and target_uuid.
   * @param list<string> $warnings
   *   Mutable list of warnings collected during rehydration.
   *
   * @return array{target_id: int|string, target_revision_id?: int|string}|null
   *   The runtime field value for the item, or NULL when the target
   *   couldn't be resolved (with a warning recorded).
   */
  private function resolveItem(string $fieldName, int $delta, array $item, array &$warnings): ?array {
    $targetType = (string) ($item['target_entity_type'] ?? 'paragraph');
    $targetUuid = (string) ($item['target_uuid'] ?? '');
    if ($targetUuid === '') {
      $warnings[] = sprintf(
        'Field %s delta %d: packaged ERR item has no target_uuid; dropped.',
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
    // Use the latest local revision id when the target entity type
    // supports revisions. The packaged revision_id is local to the
    // source site and doesn't transfer — the closest stable
    // substitute is "whatever revision is current on the target.".
    if ($target instanceof RevisionableInterface && $target->getEntityType()->isRevisionable()) {
      $revisionId = $target->getRevisionId();
      if ($revisionId !== NULL) {
        $resolved['target_revision_id'] = $revisionId;
      }
    }
    return $resolved;
  }

}
