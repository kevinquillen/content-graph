<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Remote;

/**
 * The outcome of comparing one entity against a destination.
 */
final readonly class RemoteComparison {

  /**
   * Constructs a RemoteComparison.
   *
   * @param string $status
   *   One of: in_sync, differs, absent, bundle_mismatch, not_graphed,
   *   denied, forbidden, misconfigured, error.
   * @param string $destinationLabel
   *   The destination this describes.
   * @param string|null $message
   *   Operator-facing detail, when there is any.
   * @param list<array<string, mixed>> $differences
   *   PayloadDiffer output, populated only for `differs`.
   * @param string|null $remoteLabel
   *   The label the destination holds, which is often the fastest way
   *   to recognise that two environments have diverged.
   */
  public function __construct(
    public string $status,
    public string $destinationLabel,
    public ?string $message = NULL,
    public array $differences = [],
    public ?string $remoteLabel = NULL,
  ) {
  }

  /**
   * Whether the destination holds a different version of this entity.
   */
  public function differs(): bool {
    return $this->status === 'differs';
  }

  /**
   * Whether the comparison produced a usable answer at all.
   *
   * Distinguishes "I looked and here is the answer" from "I could not
   * look", which the UI must not conflate: an unreachable destination
   * reported as "in sync" would be worse than no feature.
   */
  public function isConclusive(): bool {
    return in_array($this->status, ['in_sync', 'differs', 'absent'], TRUE);
  }

}
