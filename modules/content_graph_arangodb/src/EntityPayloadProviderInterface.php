<?php

declare(strict_types=1);

namespace Drupal\content_graph_arangodb;

use Drupal\Core\Entity\EntityInterface;

/**
 * Produces the document-body `fields` block from a live entity.
 *
 * Extracted as an interface so ArangoDbSync depends on this contract
 * rather than directly on the (final) GraphNormalizer and
 * SensitiveFieldRedactor classes. Tests substitute a stub
 * implementation; production wires the default backed by both.
 */
interface EntityPayloadProviderInterface {

  /**
   * Returns the redacted, normalized field map for one entity.
   *
   * @return array<string, mixed>
   *   Field-name-keyed payload, ready to land as the `fields` block
   *   inside an ArangoDB entities document.
   */
  public function getFields(EntityInterface $entity): array;

}
