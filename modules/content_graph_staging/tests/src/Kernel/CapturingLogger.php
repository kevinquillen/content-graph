<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_staging\Kernel;

use Psr\Log\AbstractLogger;

/**
 * PSR-3 logger that records every call into an in-memory list.
 *
 * Added to the `logger.channel.content_graph_staging` channel via
 * `LoggerChannel::addLogger()` so tests can assert on what the
 * dispatcher (and retention service, etc.) logged without
 * interfering with the channel's normal behavior.
 *
 * Extends AbstractLogger so the eight per-level shorthand methods
 * (`->warning()`, `->error()`, …) all funnel into `log()`. Records
 * are simple associative arrays — keep them flat for easy
 * assertion shapes.
 */
final class CapturingLogger extends AbstractLogger {

  /**
   * The captured log records, one entry per log() call.
   *
   * @var list<array{level: string, message: string, context: array}>
   */
  public array $records = [];

  /**
   * Maps RFC 5424 integer levels to PSR-3 string level names.
   *
   * Drupal's LoggerChannel::log() converts the level to its RFC
   * integer before fanning out to registered loggers, so a logger
   * added via `addLogger()` sees `4` rather than `'warning'`.
   * Normalizing here keeps test assertions readable.
   */
  private const LEVEL_NAMES = [
    0 => 'emergency',
    1 => 'alert',
    2 => 'critical',
    3 => 'error',
    4 => 'warning',
    5 => 'notice',
    6 => 'info',
    7 => 'debug',
  ];

  /**
   * {@inheritdoc}
   */
  public function log($level, string|\Stringable $message, array $context = []): void {
    if (is_int($level) && isset(self::LEVEL_NAMES[$level])) {
      $level = self::LEVEL_NAMES[$level];
    }
    $this->records[] = [
      'level' => (string) $level,
      'message' => (string) $message,
      'context' => $context,
    ];
  }

}
