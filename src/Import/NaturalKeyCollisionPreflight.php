<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\content_graph\Package\PackageReaderInterface;
use Drupal\content_graph\TrashAwareLoader;
use Drupal\content_graph\TrashBridge;

/**
 * Reports content that looks like a duplicate of something on the target.
 *
 * Identity in this pipeline is the uuid and nothing else, which is
 * correct for content that has one origin and travels from there. It is
 * wrong for content two environments can author independently: a term
 * someone types on staging and again on production, or a DAM asset
 * synced separately on each, are the same thing to a human and two
 * unrelated entities here.
 *
 * When the local IDs happen to clash that surfaces loudly as
 * `id_collision`. When they do not, the apply creates a second copy and
 * says nothing, which is the failure worth catching: nobody inspects a
 * plan that reported success.
 *
 * A warning rather than an error, deliberately. Two entities sharing a
 * label is often legitimate, and blocking on it would obstruct routine
 * promotion to prevent something that may be intended. The operator is
 * told; the decision stays theirs.
 */
final class NaturalKeyCollisionPreflight implements ContentPreflightInterface {

  /**
   * Cap on individually named collisions.
   *
   * One badly diverged package should not bury the rest of the plan
   * under thousands of warnings.
   */
  private const REPORT_LIMIT = 25;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly TrashAwareLoader $loader,
    private readonly TrashBridge $trash,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function check(PackageReaderInterface $reader): array {
    $collisions = [];
    $overflow = 0;

    foreach ($reader->iterateEntities() as $entry) {
      $payload = $entry['payload'] ?? [];
      if (!is_array($payload)) {
        continue;
      }
      $entityType = (string) ($payload['entity_type'] ?? '');
      $uuid = (string) ($payload['uuid'] ?? '');
      if ($entityType === '' || $uuid === '') {
        continue;
      }

      // Already on the target under this uuid: same entity, and the
      // planner handles it as an update or a conflict.
      if ($this->loader->loadByUuid($entityType, $uuid) !== NULL) {
        continue;
      }

      $label = $this->packagedLabel($entityType, $payload);
      if ($label === NULL) {
        continue;
      }

      $existing = $this->findByLabel($entityType, (string) ($payload['bundle'] ?? ''), $label);
      if ($existing === NULL) {
        continue;
      }

      if (count($collisions) >= self::REPORT_LIMIT) {
        $overflow++;
        continue;
      }
      $collisions[] = sprintf(
        '%s "%s" (packaged uuid %s) has no match here, but this site already has a %s named "%s" with a different uuid (%s, id %s). Applying will create a second one.',
        $entityType,
        $label,
        $uuid,
        $entityType,
        $label,
        (string) $existing->uuid(),
        (string) $existing->id(),
      );
    }

    if ($collisions === []) {
      return [];
    }

    $findings = [];
    foreach ($collisions as $message) {
      $findings[] = [
        'code' => 'natural_key_collision',
        'message' => $message,
        'severity' => 'warning',
      ];
    }
    if ($overflow > 0) {
      $findings[] = [
        'code' => 'natural_key_collision',
        'message' => sprintf('%d further probable duplicate(s) not listed.', $overflow),
        'severity' => 'warning',
      ];
    }
    return $findings;
  }

  /**
   * Reads the label out of a packaged payload.
   *
   * @param string $entityType
   *   The entity type the payload belongs to.
   * @param array<string, mixed> $payload
   *   The packaged entity payload.
   *
   * @return string|null
   *   The label, or NULL when the type has none or it is empty.
   */
  private function packagedLabel(string $entityType, array $payload): ?string {
    $labelKey = $this->labelKey($entityType);
    if ($labelKey === NULL) {
      return NULL;
    }
    $value = $payload['fields'][$labelKey]['values'][0]['value'] ?? NULL;
    if (!is_string($value)) {
      return NULL;
    }
    $value = trim($value);
    return $value === '' ? NULL : $value;
  }

  /**
   * Finds an entity of the same type and bundle carrying this label.
   *
   * Trashed entities count: a duplicate of something sitting in the bin
   * is still a duplicate, and restoring it later would surface both.
   *
   * @param string $entityType
   *   The entity type to search.
   * @param string $bundle
   *   The packaged bundle, or an empty string when unbundled.
   * @param string $label
   *   The label to match.
   *
   * @return \Drupal\Core\Entity\EntityInterface|null
   *   The first match, or NULL when nothing on the target uses it.
   */
  private function findByLabel(string $entityType, string $bundle, string $label): ?EntityInterface {
    $labelKey = $this->labelKey($entityType);
    if ($labelKey === NULL) {
      return NULL;
    }
    $definition = $this->entityTypeManager->getDefinition($entityType, FALSE);
    if ($definition === NULL) {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage($entityType);

    $conditions = [$labelKey => $label];
    $bundleKey = $definition->getKey('bundle');
    if ($bundle !== '' && is_string($bundleKey) && $bundleKey !== '') {
      $conditions[$bundleKey] = $bundle;
    }

    try {
      $matches = $this->trash->executeIgnoringTrash(
        static fn (): array => $storage->loadByProperties($conditions),
      );
    }
    catch (\Throwable) {
      // Storage that cannot be queried on these properties tells us
      // nothing either way, and a preflight must never be the reason an
      // import fails.
      return NULL;
    }

    $first = reset($matches);
    return $first instanceof EntityInterface ? $first : NULL;
  }

  /**
   * The label key for an entity type, when it has one.
   */
  private function labelKey(string $entityType): ?string {
    $definition = $this->entityTypeManager->getDefinition($entityType, FALSE);
    if ($definition === NULL) {
      return NULL;
    }
    $key = $definition->getKey('label');
    return is_string($key) && $key !== '' ? $key : NULL;
  }

}
