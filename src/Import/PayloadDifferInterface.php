<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\Core\Entity\ContentEntityInterface;

/**
 * Reports which fields a package would change on the entity it targets.
 */
interface PayloadDifferInterface {

  /**
   * Compares a packaged payload against the entity this site holds.
   *
   * Both sides are put through the same serializer, so the comparison is
   * like against like: the packaged payload was produced by it on the
   * source, and the target is run through it here.
   *
   * @param array<string, mixed> $payload
   *   A serialized entity payload from a package.
   * @param \Drupal\Core\Entity\ContentEntityInterface $target
   *   The entity this site holds under the same uuid.
   *
   * @return list<\Drupal\content_graph\Import\PayloadDiff>
   *   One entry per differing field, hash-affecting fields first and
   *   alphabetical within that, so two runs over the same pair produce the
   *   same output. Empty when the two agree.
   */
  public function diff(array $payload, ContentEntityInterface $target): array;

}
