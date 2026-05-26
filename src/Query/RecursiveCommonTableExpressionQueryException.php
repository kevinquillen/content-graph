<?php

declare(strict_types=1);

namespace Drupal\content_graph\Query;

/**
 * Thrown when the recursive Common Table Expression builder rejects
 * an invalid construction.
 *
 * Build-time errors only (bad identifier, missing anchor, bind-variable
 * collision, etc.). Runtime database errors surface as the underlying
 * connection's exceptions and aren't wrapped here.
 */
final class RecursiveCommonTableExpressionQueryException extends \RuntimeException {

}
