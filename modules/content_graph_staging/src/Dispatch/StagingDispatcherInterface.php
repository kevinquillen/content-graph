<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Dispatch;

/**
 * Builds a content_graph package from roots and pushes it to one target.
 *
 * Pushes to a single StagingDestination. The dispatcher is the single
 * integration point between the package
 * builder, the async remote client, and the dispatch log. Editor
 * surfaces (bulk action, per-node link, drush command) all funnel
 * through here so log records and error handling are consistent.
 */
interface StagingDispatcherInterface {

  /**
   * Dispatches the package built from the given roots.
   *
   * @param list<array{entity_type: string, uuid: string}> $roots
   *   The closure roots to bundle into a single package. Closure
   *   traversal is the builder's job; the dispatcher just hands the
   *   list through.
   * @param string $destinationId
   *   StagingDestination machine name.
   * @param string|null $note
   *   Free-text note forwarded to the remote as the import job's
   *   note (shown in /admin/content/content-graph/import-jobs on
   *   the remote). NULL means no note.
   * @param string|null $operatorUuid
   *   UUID of the user invoking the dispatch (for log + manifest
   *   attribution). NULL falls back to the current user.
   * @param bool $includePendingTrash
   *   Whether to merge unacknowledged Trash and restore transitions for the
   *   selected destination into the package roots.
   *
   * @throws \InvalidArgumentException
   *   When the destination does not exist or is misconfigured.
   * @throws \RuntimeException
   *   When key lookup fails — the operator must fix Key configuration.
   *   Transport-level push failures DO NOT throw; they return a
   *   DispatchResult with `error` set so callers can persist the
   *   attempt in the dispatch log.
   */
  public function dispatch(
    array $roots,
    string $destinationId,
    ?string $note = NULL,
    ?string $operatorUuid = NULL,
    bool $includePendingTrash = FALSE,
  ): DispatchResult;

  /**
   * Builds a package and asks the remote to run the planner in dry-run.
   *
   * Same security gates as dispatch() (destination must exist + be
   * protected-permission-cleared if applicable, current user must
   * have view-access to each root). Difference: no log row is
   * written, no queue insert happens on the remote, and the package
   * is discarded on both ends after the planner runs.
   *
   * Intended for "preview before commit" confirm-form flows.
   *
   * @return array
   *   Verbatim planner result from the remote: package_uuid,
   *   validation, preflight, counts_by_status, can_apply, items.
   *
   * @throws \InvalidArgumentException|\RuntimeException
   *   Same shape as dispatch().
   */
  public function preview(
    array $roots,
    string $destinationId,
    ?string $operatorUuid = NULL,
    bool $includePendingTrash = FALSE,
  ): array;

}
