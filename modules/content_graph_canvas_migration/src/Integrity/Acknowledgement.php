<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Integrity;

/**
 * One operator acknowledgement of a drop class.
 *
 * Returned by `AcknowledgementRepositoryInterface::get()` and
 * `::all()`. Persisted as a row in `canvas_migration_acknowledgement`.
 *
 * The `signature` is the canonical key — operators reference it
 * verbatim when acknowledging or revoking. The `acknowledgedAt`
 * timestamp is wall-clock time of the most recent acknowledgement
 * (a revoke + re-acknowledge sequence resets it).
 */
final readonly class Acknowledgement {

  public function __construct(
    public string $signature,
    public int $acknowledgedByUid,
    public int $acknowledgedAt,
    public ?string $note,
  ) {
  }

}
