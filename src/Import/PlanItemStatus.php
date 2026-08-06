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
 *   Informational: missing_optional_dependency
 *   Block: missing_bundle, missing_field, field_type_mismatch,
 *          missing_module, missing_dependency, unsupported_entity_type,
 *          asset_missing, id_collision, blocked
 *
 * The planner returns blocking statuses so the operator sees every
 * problem at once. The applier refuses to write any item with a
 * blocking status until every block in the plan is resolved.
 */
enum PlanItemStatus: string {

  case Create = 'create';
  case CreateRevision = 'create_revision';
  case SkipIdentical = 'skip_identical';

  // The package carries a deleted entity that this target has never had.
  //
  // Without this it plans as Create, and the target grows a brand-new
  // entity whose only purpose is to sit in the trash: a local ID consumed,
  // a row in the bin nobody put there, and a thing an editor can restore
  // into existence on a site where it never existed.
  //
  // Deletion is the one promotion with nothing to promote when the target
  // is already in the desired state. Absent is that state, and it is
  // reached far more often than it looks: content authored on one
  // environment and deleted before it was ever pushed, or content the two
  // sites created independently and so hold under different uuids.
  //
  // Reported rather than silent, because "your deletion did nothing here"
  // and "your deletion applied" are different outcomes and the operator
  // asked for the second one.
  case SkipAbsentDeletion = 'skip_absent_deletion';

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

  // Referenced by the closure, absent from both package and target, but
  // through a field that is not required.
  //
  // Reported rather than blocked. The reference is already dangling on
  // the source, since the entity is gone there too, and Drupal tolerates
  // that: a formatter skips an unresolvable target silently. Blocking
  // would mean content could never be promoted until someone edited it to
  // strip a dead reference, which is a real obstruction for content
  // pointing at something purged from every environment long ago.
  //
  // A required field still blocks, because there the reference is part of
  // the content's contract rather than incidental to it.
  case MissingOptionalDependency = 'missing_optional_dependency';
  case UnsupportedEntityType = 'unsupported_entity_type';
  case AssetMissing = 'asset_missing';

  // The package carries an entity whose ID is already occupied on the
  // target by a different entity. Serialized payloads include the ID
  // field, so an apply would try to insert at an ID that exists, and the
  // source ID is deliberately preserved: config that references an entity
  // by ID, Views filters especially, breaks the moment two environments
  // allocate IDs independently.
  //
  // Detected rather than left to fail, because unhandled it surfaced as a
  // raw database integrity error partway through an apply, naming a
  // constraint rather than the content. Blocking, and it cannot be
  // resolved by re-running: either the target entity or the source one has
  // to be dealt with by a human.
  case IdCollision = 'id_collision';

  case Blocked = 'blocked';

  /**
   * Statuses the applier may act on without operator intervention.
   *
   * @return list<self>
   *   The statuses the applier can act on unattended.
   */
  public static function applySafe(): array {
    return [self::Create, self::CreateRevision, self::SkipIdentical, self::SkipAbsentDeletion];
  }

  /**
   * Whether this status prevents the applier from running.
   */
  public function isBlocking(): bool {
    return match ($this) {
      self::Create, self::CreateRevision, self::SkipIdentical => FALSE,
      self::MissingOptionalDependency, self::SkipAbsentDeletion => FALSE,
      default => TRUE,
    };
  }

  /**
   * Whether the applier has anything to do for this item.
   *
   * MissingOptionalDependency names an entity the package does not
   * contain, so there is no payload and nothing to write. Without this
   * the applier's "package has no payload for this plan item" check
   * would abort the whole run on a purely informational row.
   *
   * SkipAbsentDeletion does have a payload and deliberately declines to
   * use it: writing it is exactly the phantom this status exists to
   * prevent.
   */
  public function isApplicable(): bool {
    return $this !== self::MissingOptionalDependency && $this !== self::SkipAbsentDeletion;
  }

}
