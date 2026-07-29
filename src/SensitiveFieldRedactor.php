<?php

declare(strict_types=1);

namespace Drupal\content_graph;

use Drupal\Core\Config\ConfigFactoryInterface;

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
 *
 * Extending the denylist:
 * - **Preferred** — `drush config:set content_graph.redactor field_names`
 *   to a list including your custom field machine names (e.g.
 *   `['pass', 'field_api_token', 'field_oauth_refresh']`).
 *   Config-sync friendly; survives rebuilds.
 * - **Service override** — register a service decoration that calls
 *   `SensitiveFieldRedactor::__construct` with the explicit list.
 *   Use this only when config-sync is not the right channel.
 *
 * Sites with custom fields holding tokens, API keys, encrypted-field
 * ciphertext, or oauth credentials MUST extend the denylist — the
 * defaults only cover the user password.
 */
final readonly class SensitiveFieldRedactor {

  public const PLACEHOLDER = '***redacted***';

  /**
   * Default denylist when neither constructor arg nor config supply one.
   *
   * Limited to the user password — anything else is operator-specific.
   */
  public const DEFAULT_FIELD_NAMES = ['pass'];

  /**
   * The denylist of field names to redact.
   *
   * @var array<string, true>
   *   Field names keyed for O(1) lookup.
   */
  private array $denylist;

  /**
   * Constructs a sensitive field redactor.
   *
   * @param string[] $fieldNames
   *   Field names to redact. Defaults to the user password field.
   */
  public function __construct(array $fieldNames = self::DEFAULT_FIELD_NAMES) {
    $this->denylist = array_fill_keys($fieldNames, TRUE);
  }

  /**
   * Creates a redactor with the denylist pulled from configuration.
   *
   * Reads `content_graph.redactor:field_names`, falling back to the default
   * when the config is unset or empty. The config-driven list REPLACES the
   * default (it doesn't merge). To keep `pass` in the denylist alongside your
   * additions, include it explicitly in the config value.
   */
  public static function fromConfig(ConfigFactoryInterface $configFactory): self {
    $configured = $configFactory->get('content_graph.redactor')->get('field_names');
    if (is_array($configured) && $configured !== []) {
      $names = array_values(array_filter(
        array_map('strval', $configured),
        static fn (string $n): bool => $n !== '',
      ));
      if ($names !== []) {
        return new self($names);
      }
    }
    return new self(self::DEFAULT_FIELD_NAMES);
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
   *   The field names that are redacted.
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
   *   The readable field map keyed by field name.
   *
   * @return array<string, mixed>
   *   The field map with redacted entries replaced by the placeholder.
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
