<?php

declare(strict_types=1);

namespace Drupal\content_graph_arangodb;

use Drupal\content_graph\GraphNormalizer;
use Drupal\content_graph\SensitiveFieldRedactor;
use Drupal\Core\Entity\EntityInterface;

/**
 * Default payload provider — wraps GraphNormalizer + SensitiveFieldRedactor.
 *
 * Runs the entity through the same redact+normalize pipeline the
 * package builder uses, then returns just the `fields` block so the
 * sync class can drop it into the ArangoDB document under that key.
 */
final readonly class DefaultEntityPayloadProvider implements EntityPayloadProviderInterface {

  public function __construct(
    private GraphNormalizer $normalizer,
    private SensitiveFieldRedactor $redactor,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function getFields(EntityInterface $entity): array {
    $normalized = $this->redactor->redactNormalizedPayload(
      $this->normalizer->normalize($entity),
    );
    return $normalized['fields'] ?? [];
  }

}
