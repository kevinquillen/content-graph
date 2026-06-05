<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_staging\Unit;

use Drupal\content_graph_staging\Dispatch\TransportPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Pure-function tests for the transport policy.
 *
 * Covers the rule documented in TransportPolicy:
 *
 *  - HTTPS always passes.
 *  - HTTP passes only when `insecure_allowed` is TRUE AND the host
 *    is a recognized local-development pattern.
 *  - HTTP to a public host fails even with the flag set.
 *  - Non-HTTP(S) schemes fail.
 *  - Empty, unparseable, and scheme/host-incomplete URLs all fail —
 *    the policy is the backstop for config-sync paths that bypass
 *    the form's URL validator, so it must not delegate.
 */
#[Group('content_graph_staging')]
final class TransportPolicyTest extends TestCase {

  /**
   * @return iterable<string, array{0: string, 1: bool, 2: bool}>
   *   [url, insecure_allowed, expected_pass]
   */
  public static function policyMatrix(): iterable {
    yield 'https public host passes regardless of flag' => [
      'https://prod.example.com', FALSE, TRUE,
    ];
    yield 'https with insecure flag still passes' => [
      'https://prod.example.com', TRUE, TRUE,
    ];
    yield 'http public host fails without flag' => [
      'http://prod.example.com', FALSE, FALSE,
    ];
    yield 'http public host fails even with flag set' => [
      'http://prod.example.com', TRUE, FALSE,
    ];
    yield 'http localhost requires the flag' => [
      'http://localhost', FALSE, FALSE,
    ];
    yield 'http localhost passes with the flag' => [
      'http://localhost', TRUE, TRUE,
    ];
    yield 'http loopback IP passes with the flag' => [
      'http://127.0.0.1:8080', TRUE, TRUE,
    ];
    yield 'http ipv6 loopback passes with the flag' => [
      'http://[::1]:8000', TRUE, TRUE,
    ];
    yield 'http .test passes with the flag' => [
      'http://acme.test', TRUE, TRUE,
    ];
    yield 'http .ddev.site passes with the flag' => [
      'http://content-graph.ddev.site', TRUE, TRUE,
    ];
    yield 'http .lndo.site passes with the flag' => [
      'http://content-graph.lndo.site', TRUE, TRUE,
    ];
    yield 'http .localhost passes with the flag' => [
      'http://myapp.localhost', TRUE, TRUE,
    ];
    yield 'host case is normalized' => [
      'http://LOCALHOST:8080', TRUE, TRUE,
    ];
    yield 'ftp scheme rejected outright' => [
      'ftp://prod.example.com', TRUE, FALSE,
    ];
    yield 'file scheme rejected outright' => [
      'file:///etc/passwd', TRUE, FALSE,
    ];
    // Strict — the policy is the backstop for config-sync paths that
    // bypass the form's URL validator. Form-validated input never
    // reaches us empty/malformed, so rejecting these is dead-code via
    // the form path but load-bearing via the dispatch path.
    yield 'empty string rejected' => [
      '', FALSE, FALSE,
    ];
    yield 'unparseable garbage rejected' => [
      'not-a-url-at-all', FALSE, FALSE,
    ];
    yield 'scheme without host rejected' => [
      'http://', TRUE, FALSE,
    ];
    // Suffix-only match must not match the bare TLD — `.test` should
    // require something to its left or the rule becomes too permissive.
    yield 'bare .test as full host does not pass' => [
      'http://test', TRUE, FALSE,
    ];
  }

  #[DataProvider('policyMatrix')]
  public function testPolicy(string $url, bool $insecureAllowed, bool $expectedPass): void {
    $violation = TransportPolicy::violation($url, $insecureAllowed);
    if ($expectedPass) {
      $this->assertNull(
        $violation,
        sprintf('Expected URL %s (insecure=%s) to pass; got violation: %s', $url, $insecureAllowed ? 'true' : 'false', (string) $violation),
      );
    }
    else {
      $this->assertNotNull(
        $violation,
        sprintf('Expected URL %s (insecure=%s) to fail; policy returned NULL', $url, $insecureAllowed ? 'true' : 'false'),
      );
    }
  }

}
