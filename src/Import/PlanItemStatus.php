<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

/**
 * Outcome status for a single entity in an import plan.
 *
 * Statuses fall into three families:
 *
 *   Apply-safe: create, create_revision, skip_identical
 *   Operator-decision: conflict (target diverged since last known import)
 *   Block: missing_bundle, missing_field, field_type_mismatch,
 *          missing_module, missing_dependency, unsupported_entity_type,
 *          asset_missing, blocked
 *
 * The planner returns blocking statuses so the operator sees every
 * problem at once. The applier refuses to write any item with a
 * blocking status until every block in the plan is resolved.
 */
enum PlanItemStatus: string {

  case Create = 'create';
  case CreateRevision = 'create_revision';
  case SkipIdentical = 'skip_identical';

  // Reserved for the future import-log-aware planner. Emitted when the
  // target's current hash differs from both the package's hash and the
  // last-imported hash recorded on the target, meaning the target
  // changed independently. Not currently emitted because the import log
  // does not yet exist; tracked separately.
  case Conflict = 'conflict';

  case MissingBundle = 'missing_bundle';
  case MissingField = 'missing_field';
  case FieldTypeMismatch = 'field_type_mismatch';
  case MissingModule = 'missing_module';
  case MissingDependency = 'missing_dependency';
  case UnsupportedEntityType = 'unsupported_entity_type';
  case AssetMissing = 'asset_missing';
  case Blocked = 'blocked';

  /**
   * Statuses the applier may act on without operator intervention.
   *
   * @return list<self>
   *   The statuses the applier can act on unattended.
   */
  public static function applySafe(): array {
    return [self::Create, self::CreateRevision, self::SkipIdentical];
  }

  /**
   * Whether this status prevents the applier from running.
   */
  public function isBlocking(): bool {
    return match ($this) {
      self::Create, self::CreateRevision, self::SkipIdentical => FALSE,
      default => TRUE,
    };
  }

}
