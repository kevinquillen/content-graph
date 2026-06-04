<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Integrity;

/**
 * Stores operator acknowledgements of integrity drops, keyed by
 * content-addressable signature.
 *
 * One signature → one acknowledgement (upsert semantics). Calling
 * `acknowledge()` on an already-acknowledged signature refreshes
 * the timestamp and note rather than creating a duplicate row.
 * This mirrors operator intuition: re-acknowledging means "I still
 * acknowledge this, and here's an updated note."
 */
interface AcknowledgementRepositoryInterface {

  /**
   * Records an acknowledgement (or refreshes an existing one).
   *
   * @param string $signature
   *   The drop-class signature being acknowledged.
   * @param int $uid
   *   The acknowledging operator's user id.
   * @param string|null $note
   *   Optional human-readable note for audit purposes.
   *
   * @return Acknowledgement
   *   The persisted acknowledgement.
   */
  public function acknowledge(string $signature, int $uid, ?string $note = NULL): Acknowledgement;

  /**
   * Removes an acknowledgement. No-op if not present.
   */
  public function revoke(string $signature): void;

  /**
   * Whether a signature has an active acknowledgement.
   */
  public function isAcknowledged(string $signature): bool;

  /**
   * Loads one acknowledgement, or NULL when absent.
   */
  public function get(string $signature): ?Acknowledgement;

  /**
   * Returns the set of input signatures that have acknowledgements.
   *
   * Batch operation used by the integrity verifier to reconcile a
   * page's drops with the acknowledgement store in one query.
   *
   * @param list<string> $signatures
   *
   * @return array<string, true>
   *   Map keyed by signature; values always TRUE. Signatures absent
   *   from the map have no acknowledgement.
   */
  public function acknowledgedSet(array $signatures): array;

  /**
   * Returns every acknowledgement, most-recent first.
   *
   * @return list<Acknowledgement>
   */
  public function all(): array;

}
