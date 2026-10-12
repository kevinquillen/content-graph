<?php

declare(strict_types=1);

namespace Drupal\content_graph_access_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;

/**
 * Refuses downloads of private files under one directory.
 *
 * Stands in for a contrib module that restricts private files beyond
 * core's reference-based rule, which entity access on the file already
 * covers. Reads the current user, as real implementations do, so the
 * caller has to switch to the account it is asking about.
 */
final class RestrictedFileDownloadHooks {

  /**
   * Prefix of the URIs this refuses.
   */
  public const RESTRICTED_PREFIX = 'private://restricted/';

  /**
   * Permission that lifts the refusal.
   */
  public const PERMISSION = 'download content graph restricted test files';

  public function __construct(
    private readonly AccountInterface $currentUser,
  ) {
  }

  /**
   * Returns -1 for a restricted URI unless the permission is held.
   */
  #[Hook('file_download')]
  public function fileDownload(string $uri): ?int {
    if (!str_starts_with($uri, self::RESTRICTED_PREFIX) || $this->currentUser->hasPermission(self::PERMISSION)) {
      return NULL;
    }

    return -1;
  }

}
