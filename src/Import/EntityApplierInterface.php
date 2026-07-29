<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\Core\Entity\EntityInterface;

/**
 * Applies a single packaged entity payload onto the target site.
 *
 * The applier writes one entity at a time. Orchestration (topo sort,
 * audit log writes, error aggregation) lives in ImportApplier so this
 * service can be tested and overridden per-entity-type without
 * inheriting orchestration complexity.
 */
interface EntityApplierInterface {

  /**
   * Applies an entity payload according to the plan item's status.
   *
   * @param \Drupal\content_graph\Import\ImportPlanItem $item
   *   The plan item driving the apply. Only Create / CreateRevision /
   *   SkipIdentical statuses are accepted; anything else returns an
   *   error result.
   * @param array $payload
   *   The packaged entity payload as produced by ContentEntitySerializer.
   * @param \Drupal\Core\Entity\EntityInterface|null $existing
   *   The matched target entity, or NULL for Create. The applier loads
   *   nothing on its own; the orchestrator passes the matched entity.
   *
   * @return \Drupal\content_graph\Import\EntityApplierResult
   *   The outcome of applying the entity payload.
   */
  public function apply(ImportPlanItem $item, array $payload, ?EntityInterface $existing): EntityApplierResult;

}
