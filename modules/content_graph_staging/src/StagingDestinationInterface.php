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
   * Whether the destination accepts plaintext HTTP for local-dev hosts.
   *
   * Defaults to FALSE. Setting TRUE permits `http://` URLs *only* when
   * the host matches `TransportPolicy`'s local-dev allow-list
   * (`localhost`, `127.0.0.1`, `*.test`, `*.ddev.site`, etc.);
   * non-local hosts are still required to use HTTPS regardless.
   *
   * **TLS verification is always strict.** Setting this flag does
   * NOT relax certificate validation — Guzzle's default
   * `verify: true` is in effect for every outbound request. If
   * self-signed-HTTPS support is ever needed, it's a separate
   * deliberate implementation, not a side effect of this flag.
   *
   * The dispatcher logs a warning at every dispatch when this is
   * set so the persistent presence of a permissive-transport config
   * stays visible in dblog.
   */
  public function isInsecureAllowed(): bool;

  /**
   * Whether dispatching to this destination requires the additional
   * `dispatch to protected destinations` permission.
   *
   * Defaults to FALSE. Operators flip this on for production-grade
   * destinations to keep editors with the basic send permission from
   * routing content there. The basic send permission is still
   * required; this is layered on top.
   */
  public function isProtected(): bool;

}
