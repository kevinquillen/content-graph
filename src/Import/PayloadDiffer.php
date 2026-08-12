<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\content_graph\ContentGraphProviderManagerInterface;
use Drupal\content_graph\Package\ContentEntitySerializerInterface;
use Drupal\content_graph\SensitiveFieldRedactor;
use Drupal\Core\Entity\ContentEntityInterface;

/**
 * Reports which fields a package would change on the entity it targets.
 *
 * A conflict says the target diverged; it does not say how. Without that,
 * resolving one means opening two revisions and comparing them by eye,
 * which is why the block currently reads as rigid rather than informative.
 *
 * Both sides are rendered the way a package carries them, through the
 * provider rather than the bare serializer, so the two are the same
 * shape and any difference found is a real one rather than an artefact
 * of how each side was rendered.
 *
 * That distinction is not academic. A provider may post-process what
 * the serializer produced, and Canvas does: it rewrites component
 * `inputs` from local `target_id` to portable `target_uuid` on export.
 * Comparing a packaged payload against a raw serialization compared
 * rewritten against unrewritten, and reported `components` as changed
 * on every canvas_page whether or not anything had.
 *
 * Two things are reported rather than filtered out.
 *
 * Fields outside the content hash — `changed` above all — differ constantly
 * without having caused the conflict, since the hash is narrowed to what
 * the provider says actually ships. Dropping them would hide real
 * differences a reviewer might care about; leaving them unmarked would bury
 * the one that matters. They are marked instead, and sorted last.
 *
 * Redacted fields hold the same placeholder on both sides, so they compare
 * equal whatever the underlying values are. Reporting them as unchecked is
 * honest; reporting them as identical would not be.
 *
 * Scoped to the default translation. Translations carry their own field
 * maps and comparing them multiplies the surface for a case that has not
 * been shown to matter yet — recorded as a limit in ADR 0008 rather than
 * quietly omitted.
 */
final readonly class PayloadDiffer implements PayloadDifferInterface {

  public function __construct(
    private ContentEntitySerializerInterface $serializer,
    private ContentGraphProviderManagerInterface $providerManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function diff(array $payload, ContentEntityInterface $target): array {
    $packagedFields = $this->fieldsOf($payload);
    $targetFields = $this->fieldsOf($this->serializeAsPackaged($target));
    $hashable = $this->hashableFields($target);

    $differences = [];

    foreach (array_unique([...array_keys($packagedFields), ...array_keys($targetFields)]) as $fieldName) {
      $difference = $this->compareField(
        (string) $fieldName,
        $packagedFields,
        $targetFields,
        $hashable,
      );

      if ($difference !== NULL) {
        $differences[] = $difference;
      }
    }

    // Hash-affecting differences first, since those are the ones that
    // caused the conflict, then alphabetical so two runs over the same pair
    // produce the same order.
    usort(
      $differences,
      static fn (PayloadDiff $a, PayloadDiff $b): int => [
        !$a->affectsHash,
        $a->fieldName,
      ] <=> [
        !$b->affectsHash,
        $b->fieldName,
      ],
    );

    return $differences;
  }

  /**
   * Compares one field across both sides, or NULL when they agree.
   *
   * @param string $fieldName
   *   The field to compare.
   * @param array<string, mixed> $packagedFields
   *   The package's field map.
   * @param array<string, mixed> $targetFields
   *   This site's field map.
   * @param list<string>|null $hashable
   *   Fields the content hash is computed from, or NULL when the provider
   *   does not narrow them and every field counts.
   */
  private function compareField(
    string $fieldName,
    array $packagedFields,
    array $targetFields,
    ?array $hashable,
  ): ?PayloadDiff {
    $inPackage = array_key_exists($fieldName, $packagedFields);
    $inTarget = array_key_exists($fieldName, $targetFields);

    $packaged = $inPackage ? $this->valuesOf($packagedFields[$fieldName]) : NULL;
    $target = $inTarget ? $this->valuesOf($targetFields[$fieldName]) : NULL;

    $affectsHash = $hashable === NULL || in_array($fieldName, $hashable, TRUE);

    // A redacted field is the same placeholder on both sides regardless of
    // what it holds, so there is nothing to compare and nothing to report
    // beyond the fact that it was skipped.
    if ($this->isRedacted($packaged) || $this->isRedacted($target)) {
      return new PayloadDiff(
        fieldName: $fieldName,
        kind: PayloadDiff::CHANGED,
        packaged: $packaged,
        target: $target,
        affectsHash: $affectsHash,
        redacted: TRUE,
      );
    }

    if ($inPackage && !$inTarget) {
      return new PayloadDiff($fieldName, PayloadDiff::ADDED, $packaged, NULL, $affectsHash);
    }

    if (!$inPackage && $inTarget) {
      return new PayloadDiff($fieldName, PayloadDiff::REMOVED, NULL, $target, $affectsHash);
    }

    // Loose comparison would call '0' and 0 equal, which they are not once
    // one of them is about to be written over the other.
    if ($packaged === $target) {
      return NULL;
    }

    return new PayloadDiff($fieldName, PayloadDiff::CHANGED, $packaged, $target, $affectsHash);
  }

  /**
   * The `fields` map from a serialized payload.
   *
   * @param array<string, mixed> $payload
   *   A serialized entity payload.
   *
   * @return array<string, mixed>
   *   The field map, or empty when the payload carries none.
   */
  private function fieldsOf(array $payload): array {
    return isset($payload['fields']) && is_array($payload['fields']) ? $payload['fields'] : [];
  }

  /**
   * The values of one serialized field.
   *
   * A field is emitted as `['type' => …, 'values' => …]`, and the type is
   * not part of the comparison: a field whose type differs between two
   * sites is a structural mismatch that structural preflight blocks long
   * before this runs.
   */
  private function valuesOf(mixed $field): mixed {
    if (is_array($field) && array_key_exists('values', $field)) {
      return $field['values'];
    }

    // Redaction replaces the whole field rather than its values.
    return $field;
  }

  /**
   * Whether a value is the redactor's placeholder.
   */
  private function isRedacted(mixed $value): bool {
    return $value === SensitiveFieldRedactor::PLACEHOLDER;
  }

  /**
   * The fields the content hash is computed from, if the provider narrows.
   *
   * @return list<string>|null
   *   Field names, or NULL when every field counts.
   */
  private function hashableFields(ContentEntityInterface $target): ?array {
    $hashable = $this->providerManager->getProviderForEntity($target)?->hashableFields($target);

    return is_array($hashable) ? $hashable : NULL;
  }

  /**
   * Renders the target the way a package would carry it.
   *
   * Through the provider, not the bare serializer. A provider may
   * post-process what the serializer produced, and Canvas does: it
   * rewrites every component's `inputs` from local `target_id` to
   * portable `target_uuid`, and emits the item columns in its own
   * order. Comparing that against a raw serialization compares
   * rewritten against unrewritten, so `components` reported as changed
   * on every canvas_page whether or not anything had changed. Three
   * untouched pages, three differences.
   *
   * Falling back to the bare serializer keeps entities with no provider
   * working, and costs nothing for providers that do not post-process,
   * since serializeForPackage() delegates to the same serializer.
   *
   * @return array<string, mixed>
   *   The packaged-shape payload.
   */
  private function serializeAsPackaged(ContentEntityInterface $target): array {
    $provider = $this->providerManager->getProviderForEntity($target);

    if ($provider === NULL) {
      return $this->serializer->serialize($target);
    }

    $payload = $provider->serializeForPackage($target);

    // A provider may decline an entity it nonetheless supports, in
    // which case there is no packaged form to compare against.
    return $payload === [] ? $this->serializer->serialize($target) : $payload;
  }

}
