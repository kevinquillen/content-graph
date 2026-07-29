<?php

declare(strict_types=1);

namespace Drupal\content_graph;

use Drupal\Component\Datetime\TimeInterface;

/**
 * Persists cytoscape node positions keyed by closure hash.
 *
 * The closure hash is the SHA-256 over all visible content_hashes; any
 * change to the underlying entities invalidates the cache for free
 * because the hash changes. Cached positions let the renderer paint
 * with `preset` layout and skip the slow force-directed pass on revisit.
 */
final readonly class LayoutPositionCache {

  public function __construct(
    private GraphDatabaseInterface $graphDatabase,
    private TimeInterface $time,
  ) {
  }

  /**
   * Returns the cached positions for a closure hash, or NULL on miss.
   *
   * Wrapped in try/catch so a missing table on a site that hasn't run
   * update.php yet degrades gracefully — graph still renders, just
   * without the cache speedup.
   *
   * @return array<string, array{x: float, y: float}>|null
   *   Coordinates keyed by node ID, or NULL when the hash is not cached.
   */
  public function get(string $hash): ?array {
    if (!self::isValidHash($hash)) {
      return NULL;
    }
    try {
      $rows = $this->graphDatabase->rows('content_graph_layout_cache', ['layout_hash' => $hash]);
    }
    catch (\Throwable) {
      return NULL;
    }
    $row = $rows[0] ?? NULL;
    if ($row === NULL) {
      return NULL;
    }
    $decoded = json_decode((string) $row['positions'], TRUE);
    if (!is_array($decoded)) {
      return NULL;
    }
    try {
      $this->graphDatabase->connection()
        ->update('content_graph_layout_cache')
        ->fields(['accessed' => $this->time->getCurrentTime()])
        ->condition('layout_hash', $hash)
        ->execute();
    }
    catch (\Throwable) {
      // Bumping the timestamp is best-effort; reads should still return
      // the positions even if the touch query fails.
    }
    return $decoded;
  }

  /**
   * Stores positions for a closure hash. Overwrites any prior entry.
   *
   * @param string $hash
   *   The closure hash to store positions for.
   * @param array<string, array{x: float, y: float}> $positions
   *   Coordinates keyed by node ID.
   */
  public function set(string $hash, array $positions): void {
    if (!self::isValidHash($hash) || $positions === []) {
      return;
    }
    $now = $this->time->getCurrentTime();
    try {
      $this->graphDatabase->upsert(
        'content_graph_layout_cache',
        ['layout_hash' => $hash],
        [
          'positions' => (string) json_encode($positions, JSON_UNESCAPED_SLASHES),
          'created' => $now,
          'accessed' => $now,
        ],
      );
    }
    catch (\Throwable) {
      // Writes are best-effort; failure means the next visitor pays
      // the layout cost again but the graph still works.
    }
  }

  /**
   * Validates that a hash string looks like a 64-char hex SHA-256.
   *
   * Avoids letting arbitrary route params index the table.
   */
  public static function isValidHash(string $hash): bool {
    return strlen($hash) === 64 && ctype_xdigit($hash);
  }

}
