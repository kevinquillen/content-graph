<?php

declare(strict_types=1);

namespace Drupal\content_graph\Access;

/**
 * Thrown when a package would carry content its sender may not view.
 *
 * Extends \InvalidArgumentException because that is what the dispatch
 * path already throws for an access refusal, so existing callers that
 * report those to the operator report this one too.
 */
final class PackageAccessDeniedException extends \InvalidArgumentException {

  /**
   * Constructs the exception from the problems that blocked the package.
   *
   * @param list<string> $problems
   *   One readable line per thing that blocked the package.
   */
  public function __construct(public readonly array $problems) {
    parent::__construct('The package includes content you cannot view: ' . implode(' ', $problems));
  }

}
