<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

/**
 * Tracks whether the current request is applying an import.
 *
 * Applying a package writes entities and fires the same hooks a local edit
 * fires, deliberately: an integration that acts on a change should see a
 * promoted change too. `TrashStateApplier` goes out of its way to invoke
 * Trash's storage hooks for exactly that reason.
 *
 * That is right for integrations that react to a change, and wrong for the
 * ones that *record a change to send onward*. Without a way to tell the two
 * apart, promoting a deletion to a target makes the target treat it as a
 * local deletion of its own and queue it for dispatch — the change echoes
 * back out, and between two sites that each dispatch to the other it never
 * stops.
 *
 * So this answers one question: is what you are seeing something this site
 * did, or something that arrived. It is deliberately not a way to suppress
 * hooks, which would break the integrations that should run.
 *
 * Request-scoped and non-reentrant by count rather than by flag, because an
 * apply can nest: an import log write or a rehydrator is free to trigger
 * another apply, and the inner one finishing must not declare the outer one
 * over.
 */
final class ImportContext {

  /**
   * How many applies are currently on the stack.
   */
  private int $depth = 0;

  /**
   * Whether an import is being applied right now.
   */
  public function isApplying(): bool {
    return $this->depth > 0;
  }

  /**
   * Runs a callback with this request marked as applying an import.
   *
   * @param callable $callback
   *   The work to perform.
   *
   * @return mixed
   *   Whatever the callback returned.
   */
  public function applying(callable $callback): mixed {
    $this->depth++;
    try {
      return $callback();
    }
    finally {
      // In a finally, so a failed apply does not leave the request
      // permanently believing it is importing.
      $this->depth--;
    }
  }

}
