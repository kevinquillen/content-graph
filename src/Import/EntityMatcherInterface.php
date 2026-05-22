<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\Core\Entity\EntityInterface;

/**
 * Resolves a packaged entity reference to a target-site entity.
 *
 * Default impl is UUID-based — every packaged entity carries its UUID and
 * UUIDs are guaranteed unique across sites. Per-entity-type matchers can
 * extend the default with secondary keys (e.g. user mail) by overriding
 * this service in a later commit; the interface is kept generic enough to
 * accommodate that without churn.
 */
interface EntityMatcherInterface {

  /**
   * Returns the target-site entity that corresponds to a packaged one.
   *
   * @param string $entityType
   *   The Drupal entity type ID.
   * @param string $uuid
   *   The packaged entity's UUID.
   * @param array $payload
   *   The full packaged entity payload. Available to future matchers
   *   that need secondary identifiers (mail, machine name, etc.); the
   *   default implementation ignores it.
   *
   * @return \Drupal\Core\Entity\EntityInterface|null
   *   The matched entity, or NULL when no entity on the target
   *   corresponds to the packaged one.
   */
  public function match(string $entityType, string $uuid, array $payload = []): ?EntityInterface;

}
