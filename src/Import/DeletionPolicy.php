<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

/**
 * What a target does when told an entity was deleted at the source.
 *
 * Deletion is the one promotion that cannot be undone by pushing again,
 * so the target decides what a tombstone means rather than the package
 * dictating it. A package says "this was deleted"; it does not say
 * "delete this".
 */
enum DeletionPolicy: string {

  // Record the tombstone and change nothing. The default, so a target
  // that has not opted in is unaffected by a package carrying deletions.
  case Ignore = 'ignore';

  // Unpublish, via EntityPublishedInterface::setUnpublished(). Reversible,
  // and the recommended setting: it removes the content from view without
  // stranding the references Drupal will not clean up on delete.
  //
  // Deliberately NOT "set status = 0". Only node, taxonomy_term, media and
  // block_content are publishable; user and file also have a `status` base
  // field meaning something entirely different. On a user it means blocked.
  // On a file it means temporary, and file's cron hook deletes files whose
  // status is not STATUS_PERMANENT once they age past
  // system.file.temporary_maximum_age, so writing 0 there is deletion on a
  // delay. An entity type that does not implement EntityPublishedInterface
  // cannot be unpublished and is left alone.
  case Unpublish = 'unpublish';

  // Remove the entity. Additionally requires the entity type to appear
  // in allow_hard_delete, so naming this policy is not sufficient on its
  // own to destroy anything.
  case Delete = 'delete';

  /**
   * Resolves a configured string, falling back to Ignore.
   *
   * Unrecognised values resolve to Ignore rather than throwing. A typo in
   * configuration should leave a target inert, not break every import or,
   * worse, fall through to something destructive.
   *
   * @param mixed $value
   *   The configured policy name.
   *
   * @return self
   *   The matching policy, or Ignore.
   */
  public static function fromConfigValue(mixed $value): self {
    return is_string($value) ? (self::tryFrom($value) ?? self::Ignore) : self::Ignore;
  }

  /**
   * Whether this policy changes anything on the target.
   */
  public function isActionable(): bool {
    return $this !== self::Ignore;
  }

}
