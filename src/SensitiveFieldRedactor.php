<?php

declare(strict_types=1);

namespace Drupal\content_graph;

/**
 * Centralized denylist for fields that must never leave the source site.
 *
 * Any payload destined for an HTTP response, log line, export package, or
 * remote push must pass through this service. The denylist starts with the
 * user password (`pass`) — even its hashed form is sensitive because a
 * leaked hash enables offline cracking. The list is intentionally narrow:
 * adding a field here means it is *never* shown to any caller for any
 * reason.
 *
 * The redactor does not touch the normalizer's hashing pipeline. Hashes are
 * computed over the unredacted payload so that changes to sensitive fields
 * still bump the content hash and trigger re-indexing.
 */
final readonly class SensitiveFieldRedactor {

  public const PLACEHOLDER = '***redacted***';

  /**
   * @var array<string, true>
   *   Field names keyed for O(1) lookup.
   */
  private array $denylist;

  /**
   * @param string[] $fieldNames
   *   Field names to redact. Defaults to the user password field.
   */
  public function __construct(array $fieldNames = ['pass']) {
    $this->denylist = array_fill_keys($fieldNames, TRUE);
  }

  /**
   * Reports whether the named field must be redacted.
   */
  public function isRedacted(string $fieldName): bool {
    return isset($this->denylist[$fieldName]);
  }

  /**
   * Returns the redacted denylist as a plain list.
   *
   * @return string[]
   */
  public function getRedactedFieldNames(): array {
    return array_keys($this->denylist);
  }

  /**
   * Redacts the `fields` map produced by readable-field flatteners.
   *
   * Each entry in `$fields` is keyed by field name. Redacted entries are
   * replaced with the placeholder string; everything else is returned
   * unchanged.
   *
   * @param array<string, mixed> $fields
   *
   * @return array<string, mixed>
   */
  public function redactReadableFields(array $fields): array {
    foreach ($this->denylist as $fieldName => $_) {
      if (array_key_exists($fieldName, $fields)) {
        $fields[$fieldName] = self::PLACEHOLDER;
      }
    }
    return $fields;
  }

  /**
   * Redacts the `fields` sub-map of a GraphNormalizer payload.
   *
   * The normalizer emits `['fields' => ['name' => ['type' => …, 'values' =>
   * [...]]]]`. This preserves the `type` (useful for debugging) and replaces
   * `values` with the placeholder.
   *
   * @param array $payload
   *   A normalizer payload, possibly containing a `fields` key.
   *
   * @return array
   *   The payload with sensitive field values redacted.
   */
  public function redactNormalizedPayload(array $payload): array {
    if (!isset($payload['fields']) || !is_array($payload['fields'])) {
      return $payload;
    }
    foreach ($this->denylist as $fieldName => $_) {
      if (!array_key_exists($fieldName, $payload['fields'])) {
        continue;
      }
      $entry = $payload['fields'][$fieldName];
      $payload['fields'][$fieldName] = [
        'type' => is_array($entry) ? ($entry['type'] ?? NULL) : NULL,
        'values' => self::PLACEHOLDER,
      ];
    }
    return $payload;
  }

}
