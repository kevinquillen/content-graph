<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging;

use Drupal\Core\Config\Entity\ConfigEntityInterface;

/**
 * A push target for content_graph packages.
 *
 * Holds the per-environment knobs needed to dispatch a package to a
 * remote site's `/content-graph/import-async` endpoint: URL, an
 * operator-facing label, the auth username, and a Key module key id
 * resolving to the secret. The password is NEVER stored in
 * configuration — Key module owns it, and config-sync exports only
 * the key id reference.
 */
interface StagingDestinationInterface extends ConfigEntityInterface {

  /**
   * Returns the destination's base URL (no trailing slash).
   *
   * The dispatcher appends `/content-graph/import-async` when posting.
   */
  public function getBaseUrl(): string;

  /**
   * Returns the username for basic auth against the remote.
   */
  public function getAuthUsername(): string;

  /**
   * Returns the Key module key id resolving to the auth password.
   *
   * Callers MUST use \Drupal::service('key.repository') to materialize
   * the actual secret — never read it from configuration directly.
   */
  public function getKeyId(): string;

  /**
   * Returns the per-destination push timeout in seconds.
   *
   * Defaults to 600. Configurable because staging upload sizes vary
   * widely with package contents (large media exports can legitimately
   * need minutes to upload).
   */
  public function getTimeoutSeconds(): int;

  /**
   * Whether the destination accepts insecure HTTP / skipped TLS verify.
   *
   * Defaults to FALSE. Setting TRUE is an operator decision documented
   * in ADR 0002 §7; the dispatcher passes through to Guzzle which
   * still emits a warning into the dispatch log.
   */
  public function isInsecureAllowed(): bool;

  /**
   * Whether dispatching requires the protected-destinations permission.
   *
   * Requires the additional `dispatch to protected destinations`
   * permission. Defaults to FALSE. Operators flip this on for
   * production-grade
   * destinations to keep editors with the basic send permission from
   * routing content there. The basic send permission is still
   * required; this is layered on top.
   */
  public function isProtected(): bool;

  /**
   * Ordering weight, set by dragging rows on the collection page.
   *
   * Decides the sequence destinations appear in wherever one is picked,
   * including the bulk-form dropdown on the Trash listing. Ordering that
   * dropdown is a safety affordance rather than a cosmetic one: the first
   * entry is the one selected by accident.
   */
  public function getWeight(): int;

  /**
   * Sets the ordering weight.
   *
   * @param int $weight
   *   The new weight.
   *
   * @return static
   *   The destination, for chaining.
   */
  public function setWeight(int $weight): static;

}
