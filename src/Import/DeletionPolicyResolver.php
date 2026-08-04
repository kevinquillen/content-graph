<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Resolves the deletion policy a target applies to an entity type.
 *
 * Deliberately separate configuration from `content_graph.settings`,
 * which carries the indexing scope. That answers "is this graphed", which
 * is a different question from "may a remote site remove this", and
 * sharing one switch would mean turning off indexing silently changed
 * deletion behaviour.
 *
 * Hard deletion is gated twice on purpose. A type whose policy says
 * `delete` still does nothing unless it also appears in
 * `allow_hard_delete`, so no single edit to configuration can turn a
 * target destructive by accident.
 */
final class DeletionPolicyResolver {

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
  ) {
  }

  /**
   * Returns the effective policy for an entity type.
   *
   * A policy of Delete for a type absent from `allow_hard_delete` is
   * downgraded to Unpublish rather than refused outright: the operator's
   * intent was clearly to remove the content from view, and the safe half
   * of that intent can be honoured while the irreversible half is not.
   *
   * @param string $entityTypeId
   *   The entity type being considered.
   *
   * @return \Drupal\content_graph\Import\DeletionPolicy
   *   The policy this target will apply.
   */
  public function forEntityType(string $entityTypeId): DeletionPolicy {
    $config = $this->configFactory->get('content_graph.deletions');

    $policies = $config->get('policies');
    $configured = is_array($policies) ? ($policies[$entityTypeId] ?? NULL) : NULL;
    $policy = $configured !== NULL
      ? DeletionPolicy::fromConfigValue($configured)
      : DeletionPolicy::fromConfigValue($config->get('default_policy'));

    if ($policy === DeletionPolicy::Delete && !$this->hardDeleteAllowed($entityTypeId)) {
      return DeletionPolicy::Unpublish;
    }
    return $policy;
  }

  /**
   * Whether an entity type is allowed to be hard deleted at all.
   *
   * @param string $entityTypeId
   *   The entity type being considered.
   *
   * @return bool
   *   TRUE when the type is explicitly allowlisted.
   */
  public function hardDeleteAllowed(string $entityTypeId): bool {
    $allowed = $this->configFactory->get('content_graph.deletions')->get('allow_hard_delete');
    if (!is_array($allowed)) {
      return FALSE;
    }
    // Tolerates both a list and a keyed map, since config sequences and
    // checkbox-derived arrays serialise differently.
    return in_array($entityTypeId, $allowed, TRUE)
      || (($allowed[$entityTypeId] ?? NULL) === $entityTypeId);
  }

}
