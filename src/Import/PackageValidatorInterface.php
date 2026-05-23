<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\content_graph\Package\PackageReaderInterface;

/**
 * Validates the structural integrity of a promotion package.
 *
 * Validation is the first line of defense between an untrusted package
 * file and the importer. Failures here abort the import before any
 * target-site state is read. The validator does NOT check whether the
 * target can accept the package — that is StructuralPreflight's job.
 *
 * Returns findings as a structured array rather than throwing because a
 * dry-run plan wants every problem in one pass, not the first one.
 */
interface PackageValidatorInterface {

  /**
   * Validates a package opened by the reader.
   *
   * @param \Drupal\content_graph\Package\PackageReaderInterface $reader
   *   An already-open reader. Caller is responsible for open()/close().
   *
   * @return array{
   *   valid: bool,
   *   errors: list<string>,
   *   warnings: list<string>,
   *   }
   *   `valid` is FALSE iff any error was recorded. Warnings do not
   *   invalidate the package but are surfaced for operator review.
   */
  public function validate(PackageReaderInterface $reader): array;

}
