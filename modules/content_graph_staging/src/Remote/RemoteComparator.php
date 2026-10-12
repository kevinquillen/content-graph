<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Remote;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\content_graph\GraphDatabaseInterface;
use Drupal\content_graph\Import\PayloadDiff;
use Drupal\content_graph_staging\StagingDestinationInterface;

/**
 * Answers "does that environment hold a different version of this".
 *
 * Comparison is by content hash, the same number the planner uses to
 * decide skip_identical, so this agrees with what an actual import
 * would conclude rather than offering a second opinion.
 *
 * When the hashes differ, both sides' projection documents are diffed
 * against each other. Deliberately NOT PayloadDiffer: that compares a
 * package payload against a live entity, and package payloads come
 * from ContentEntitySerializer while projection documents come from
 * GraphNormalizer. The two serializations genuinely disagree — on one
 * production node, 23 fields against 25, with four present in only one
 * of them — so diffing a document against its own entity reports seven
 * differences that do not exist. Document against document is the
 * matched pair, and it is what the hash is computed from, so the
 * differences shown are the ones that moved the hash.
 *
 * Read-only by construction: nothing here writes, and the result is a
 * value object the caller renders. Deciding whether to pull is a
 * separate problem with its own conflict and closure questions.
 */
final class RemoteComparator {

  public function __construct(
    private readonly RemoteStateReaderInterface $reader,
    private readonly GraphDatabaseInterface $graphDatabase,
  ) {
  }

  /**
   * Compares a local entity against one destination.
   */
  public function compare(StagingDestinationInterface $destination, ContentEntityInterface $entity): RemoteComparison {
    $label = $destination->label() ?: (string) $destination->id();
    $uuid = (string) $entity->uuid();
    $entityType = $entity->getEntityTypeId();

    // The local hash comes from the projection, so an entity that was
    // never indexed cannot be compared. Saying so is better than
    // computing a hash here that the planner would not agree with.
    $localRow = $this->localRow($entityType, $uuid);
    if ($localRow === NULL) {
      return new RemoteComparison(
        status: 'not_graphed',
        destinationLabel: $label,
        message: 'This entity is not in the local content graph yet, so there is nothing to compare. Reindex it first.',
      );
    }

    $result = $this->reader->fetch($destination, $entityType, $uuid);
    $status = $result['status'];

    if ($status !== 'ok') {
      return new RemoteComparison(
        status: $status === 'absent' ? 'absent' : $status,
        destinationLabel: $label,
        message: $result['message'] ?? ($status === 'absent'
          ? 'This content does not exist there, or is not visible to the configured account.'
          : NULL),
      );
    }

    $row = $result['row'] ?? [];
    $remoteBundle = (string) ($row['bundle'] ?? '');

    if ($remoteBundle !== '' && $remoteBundle !== $entity->bundle()) {
      // Same uuid, different bundle. Diffing the fields of two
      // different shapes produces noise, and this is a structural
      // problem an import would block on anyway.
      return new RemoteComparison(
        status: 'bundle_mismatch',
        destinationLabel: $label,
        message: sprintf(
          'That environment holds this uuid as a "%s", but here it is a "%s". These are not the same content.',
          $remoteBundle,
          $entity->bundle(),
        ),
        remoteLabel: $this->rowLabel($row),
      );
    }

    $remoteHash = (string) ($row['content_hash'] ?? '');
    $localHash = (string) ($localRow['content_hash'] ?? '');

    if ($remoteHash !== '' && $localHash !== '' && hash_equals($localHash, $remoteHash)) {
      return new RemoteComparison(
        status: 'in_sync',
        destinationLabel: $label,
        remoteLabel: $this->rowLabel($row),
      );
    }

    $remoteFields = $this->documentFields($row);
    $localFields = $this->documentFields($localRow);

    if ($remoteFields === NULL || $localFields === NULL) {
      // Hashes disagree but one side's fields are unavailable, usually
      // the destination's field-access filter doing its job. Report the
      // divergence without pretending to explain it.
      return new RemoteComparison(
        status: 'differs',
        destinationLabel: $label,
        message: 'That environment holds a different version. The differing fields were not disclosed to the configured account.',
        remoteLabel: $this->rowLabel($row),
      );
    }

    return new RemoteComparison(
      status: 'differs',
      destinationLabel: $label,
      differences: $this->diffDocumentFields($remoteFields, $localFields),
      remoteLabel: $this->rowLabel($row),
    );
  }

  /**
   * Diffs two projection documents field by field.
   *
   * Emitted through PayloadDiff so the shape and the value truncation
   * match what the import plan screen already renders. "Added" and
   * "removed" read from the local side: added means the destination has
   * a field this site does not.
   *
   * @param array<string, mixed> $remoteFields
   *   The destination's document fields.
   * @param array<string, mixed> $localFields
   *   This site's document fields.
   *
   * @return list<array<string, mixed>>
   *   Flattened differences, alphabetical by field.
   */
  private function diffDocumentFields(array $remoteFields, array $localFields): array {
    $names = array_unique([...array_keys($remoteFields), ...array_keys($localFields)]);
    sort($names);

    $differences = [];

    foreach ($names as $name) {
      $onRemote = array_key_exists($name, $remoteFields);
      $onLocal = array_key_exists($name, $localFields);
      $remoteValues = $remoteFields[$name]['values'] ?? NULL;
      $localValues = $localFields[$name]['values'] ?? NULL;

      if ($onRemote && $onLocal && $remoteValues === $localValues) {
        continue;
      }

      $kind = match (TRUE) {
        !$onLocal => PayloadDiff::ADDED,
        !$onRemote => PayloadDiff::REMOVED,
        default => PayloadDiff::CHANGED,
      };

      $differences[] = (new PayloadDiff(
        fieldName: (string) $name,
        kind: $kind,
        packaged: $remoteValues,
        target: $localValues,
      ))->toArray();
    }

    return $differences;
  }

  /**
   * The local projection row, or NULL when the entity is not indexed.
   *
   * @return array<string, mixed>|null
   *   The row, or NULL.
   */
  private function localRow(string $entityType, string $uuid): ?array {
    $rows = $this->graphDatabase->rows('content_graph_entity', [
      'entity_type' => $entityType,
      'uuid' => $uuid,
    ]);
    $row = reset($rows);

    return is_array($row) ? $row : NULL;
  }

  /**
   * Extracts a projection row's document fields.
   *
   * Two shapes are possible on the remote side. The access wrapper
   * merges a `fields` key already filtered by field access, which is
   * preferred precisely because it is filtered. Failing that the stored
   * `document` carries the same structure as a JSON string.
   *
   * @param array<string, mixed> $row
   *   A projection row from either side.
   *
   * @return array<string, mixed>|null
   *   The fields map, or NULL when the row carries neither.
   */
  private function documentFields(array $row): ?array {
    if (isset($row['fields']) && is_array($row['fields']) && $row['fields'] !== []) {
      return $row['fields'];
    }
    $document = $row['document'] ?? NULL;

    if (!is_string($document) || $document === '') {
      return NULL;
    }

    $decoded = json_decode($document, TRUE);

    return is_array($decoded) && isset($decoded['fields']) && is_array($decoded['fields'])
      ? $decoded['fields']
      : NULL;
  }

  /**
   * The label the destination holds for this entity.
   *
   * @param array<string, mixed> $row
   *   The destination's projection row.
   */
  private function rowLabel(array $row): ?string {
    $label = $row['label'] ?? NULL;

    if (!is_string($label)) {
      return NULL;
    }

    $label = trim($label);

    return $label === '' ? NULL : $label;
  }

}
