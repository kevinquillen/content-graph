<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Dispatch;

/**
 * Pure-function transport policy: when may a StagingDestination use
 * plaintext HTTP?
 *
 * The rule:
 *
 *  - HTTPS is required by default.
 *  - `http://` is permitted *only* when `insecure_allowed = TRUE`
 *    AND the host resolves to a local-development pattern
 *    (`localhost`, loopback IPs, `*.test`, `*.localhost`, `*.ddev.site`,
 *    `*.lndo.site`). Public hosts cannot be made plaintext by any
 *    flag — the spirit of ADR 0002 §7 is that operator override
 *    only lifts TLS for environments where TLS isn't even possible.
 *
 * Used at two boundaries:
 *
 *  1. `StagingDestinationForm::validateForm()` — catches typos in
 *     the UI before the config ever lands.
 *  2. `StagingDispatcher::dispatch()` / `::preview()` — enforces the
 *     same rule on every send, so config imported via
 *     `drush config:import` or hand-edited YAML can't smuggle an
 *     insecure destination past the form.
 *
 * Returning a violation message rather than throwing keeps the caller
 * in control of UX (form error vs. dispatcher exception vs. log).
 */
final class TransportPolicy {

  /**
   * Hostname patterns that may legitimately serve plaintext HTTP.
   *
   * Loopback addresses and conventional local-dev TLDs only. Custom
   * patterns are NOT accepted at runtime — extending this list is a
   * code change so the security review surface stays auditable.
   */
  private const LOCAL_HOSTS_EXACT = [
    'localhost',
    '127.0.0.1',
    '::1',
    '[::1]',
  ];

  private const LOCAL_HOSTS_SUFFIX = [
    '.localhost',
    '.test',
    '.ddev.site',
    '.lndo.site',
  ];

  /**
   * Returns NULL when the (base_url, insecure_allowed) pair is
   * acceptable; a human-readable violation message otherwise.
   *
   * Strict: empty, unparseable, and scheme/host-incomplete URLs all
   * count as violations. The form has Drupal's `#type: url`
   * validator in front of this so most malformed input never
   * reaches the policy via that path, but config import bypasses
   * the form — and the dispatcher's contract promises that config
   * sync can't smuggle bad destinations past transport policy. The
   * policy must own that promise.
   */
  public static function violation(string $baseUrl, bool $insecureAllowed): ?string {
    if ($baseUrl === '') {
      return 'Base URL is empty.';
    }
    $parts = parse_url($baseUrl);
    if (!is_array($parts)) {
      return sprintf('Base URL is not parseable: %s', $baseUrl);
    }
    if (!isset($parts['scheme'])) {
      return sprintf('Base URL must include a scheme (https:// or http://); got %s', $baseUrl);
    }
    $scheme = strtolower((string) $parts['scheme']);
    if ($scheme !== 'https' && $scheme !== 'http') {
      return sprintf(
        'Base URL scheme must be https:// or http://; got %s://.',
        $scheme,
      );
    }
    if (!isset($parts['host']) || $parts['host'] === '') {
      return sprintf('Base URL must include a host; got %s', $baseUrl);
    }
    if ($scheme === 'https') {
      return NULL;
    }
    // Plaintext HTTP — only acceptable when insecure_allowed AND the
    // host is a known local-dev pattern.
    if (!$insecureAllowed) {
      return 'Plaintext http:// destinations require the "Allow insecure transport" checkbox AND a local-development host (localhost, 127.0.0.1, *.test, *.ddev.site, etc.). Use https:// for any non-local destination.';
    }
    if (!self::isLocalHost((string) $parts['host'])) {
      return sprintf(
        'Plaintext http:// is only permitted for local-development hosts (localhost, 127.0.0.1, *.test, *.ddev.site, *.lndo.site, *.localhost). Host %s does not match; use https:// for this destination regardless of the insecure flag.',
        (string) $parts['host'],
      );
    }
    return NULL;
  }

  /**
   * Returns whether the host matches a known local-dev pattern.
   *
   * Comparison is case-insensitive — PHP's parse_url() preserves
   * the input case for host but DNS/HTTP treat hostnames as
   * case-insensitive, so `LOCALHOST` and `localhost` are the same
   * for policy purposes.
   */
  private static function isLocalHost(string $host): bool {
    $lower = strtolower(trim($host));
    if ($lower === '') {
      return FALSE;
    }
    if (in_array($lower, self::LOCAL_HOSTS_EXACT, TRUE)) {
      return TRUE;
    }
    foreach (self::LOCAL_HOSTS_SUFFIX as $suffix) {
      if (str_ends_with($lower, $suffix)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
