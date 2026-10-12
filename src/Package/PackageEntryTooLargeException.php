<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

/**
 * Thrown when a package entry declares more bytes than the reader will inflate.
 *
 * A distinct type so the validator can report it as a validation error
 * alongside the rest, rather than aborting on it.
 */
final class PackageEntryTooLargeException extends \RuntimeException {
}
