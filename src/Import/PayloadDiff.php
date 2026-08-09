<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

/**
 * One field's difference between a package and the target that holds it.
 *
 * Values rather than rendered text, deliberately: a form wants to display
 * them its own way, a Drush table wants them flat, and the accept/reject
 * decisions proposed in ADR 0008 need the actual value to write back.
 */
final readonly class PayloadDiff {

  /**
   * The package carries the field and the target does not.
   */
  public const ADDED = 'added';

  /**
   * The target holds the field and the package does not.
   *
   * Applying would not clear it. The applier writes only the fields a
   * payload contains, which is what stops an import blanking everything
   * the package does not mention — so this reports a difference between
   * the two, not a pending change.
   */
  public const REMOVED = 'removed';

  /**
   * Both hold the field and the values differ.
   */
  public const CHANGED = 'changed';

  /**
   * Constructs a description of one field's difference.
   *
   * @param string $fieldName
   *   The field that differs.
   * @param string $kind
   *   One of ADDED, REMOVED or CHANGED.
   * @param mixed $packaged
   *   The value the package carries, or NULL when the kind is REMOVED.
   * @param mixed $target
   *   The value this site holds, or NULL when the kind is ADDED.
   * @param bool $affectsHash
   *   Whether this field is one the content hash is computed from. A
   *   conflict is a hash disagreement, so fields outside the hash differ
   *   without having caused it — `changed` timestamps most of all. Marked
   *   rather than hidden, because a reviewer comparing two sites wants to
   *   see everything but needs to know which differences are the point.
   * @param bool $redacted
   *   Whether either side was redacted by SensitiveFieldRedactor. Both
   *   sides then hold the same placeholder, so they compare equal whatever
   *   the real values are. Reported so the field reads as unchecked rather
   *   than as verified identical.
   */
  public function __construct(
    public string $fieldName,
    public string $kind,
    public mixed $packaged = NULL,
    public mixed $target = NULL,
    public bool $affectsHash = TRUE,
    public bool $redacted = FALSE,
  ) {
  }

  /**
   * Array form, for Drush output and the stored plan detail.
   *
   * @param int $maxLength
   *   Values longer than this are truncated. The plan detail is stored as
   *   JSON in the import log, and a body field would bloat the column
   *   without being readable in a table anyway. 0 disables truncation, for
   *   callers that need the value rather than a display of it.
   *
   * @return array<string, mixed>
   *   The difference as a plain array.
   */
  public function toArray(int $maxLength = 500): array {
    return [
      'field' => $this->fieldName,
      'kind' => $this->kind,
      'packaged' => $this->summarise($this->packaged, $maxLength),
      'target' => $this->summarise($this->target, $maxLength),
      'affects_hash' => $this->affectsHash,
      'redacted' => $this->redacted,
    ];
  }

  /**
   * Renders one side of the difference for display, truncated.
   *
   * Field values are lists of items, each a map of properties, so there is
   * no single "the value" to print. JSON keeps the shape visible, which is
   * what a reviewer needs when the difference is a changed delta or a
   * reference target rather than a changed string.
   */
  private function summarise(mixed $value, int $maxLength): mixed {
    if ($value === NULL) {
      return NULL;
    }

    $rendered = is_scalar($value) ? (string) $value : json_encode($value);

    if ($rendered === FALSE) {
      return '(unrenderable value)';
    }

    if ($maxLength > 0 && mb_strlen($rendered) > $maxLength) {
      return mb_substr($rendered, 0, $maxLength - 1) . '…';
    }

    return $rendered;
  }

}
