<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Unit\Import;

use Drupal\content_graph\Import\ContentPreflightAggregator;
use Drupal\content_graph\Import\ContentPreflightInterface;
use Drupal\content_graph\Package\PackageReaderInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests that ContentPreflightAggregator collects every preflight's findings.
 */
#[CoversClass(ContentPreflightAggregator::class)]
#[Group('content_graph')]
final class ContentPreflightAggregatorTest extends UnitTestCase {

  /**
   * An aggregator with no checks returns no findings.
   */
  public function testEmptyAggregatorReturnsNoFindings(): void {
    $aggregator = new ContentPreflightAggregator();
    $reader = $this->createStub(PackageReaderInterface::class);
    $this->assertSame([], $aggregator->check($reader));
  }

  /**
   * Merges findings from every registered check in order.
   */
  public function testMergesFindingsFromAllChecks(): void {
    $aggregator = new ContentPreflightAggregator();
    $aggregator->addCheck($this->checkReturning([
      ['code' => 'a', 'message' => 'first', 'severity' => 'warning'],
    ]));
    $aggregator->addCheck($this->checkReturning([
      ['code' => 'b', 'message' => 'second', 'severity' => 'error'],
      ['code' => 'c', 'message' => 'third', 'severity' => 'warning'],
    ]));

    $findings = $aggregator->check($this->createStub(PackageReaderInterface::class));
    $this->assertCount(3, $findings);
    $this->assertSame(['a', 'b', 'c'], array_map(static fn ($f) => $f['code'], $findings));
  }

  /**
   * Captures a throwing check as a warning finding.
   */
  public function testThrowingCheckIsCapturedAsWarning(): void {
    $aggregator = new ContentPreflightAggregator();
    $aggregator->addCheck($this->checkReturning([
      ['code' => 'ok', 'message' => 'before', 'severity' => 'warning'],
    ]));
    $aggregator->addCheck(new class implements ContentPreflightInterface {

      /**
       * {@inheritdoc}
       */
      public function check(PackageReaderInterface $reader): array {
        throw new \RuntimeException('boom');
      }

    });
    $aggregator->addCheck($this->checkReturning([
      ['code' => 'after', 'message' => 'still runs', 'severity' => 'warning'],
    ]));

    $findings = $aggregator->check($this->createStub(PackageReaderInterface::class));
    $this->assertCount(3, $findings);
    $codes = array_map(static fn ($f) => $f['code'], $findings);
    $this->assertSame(['ok', 'preflight_internal_error', 'after'], $codes);
    // The captured exception finding is a warning, not an error — one
    // misbehaving check shouldn't auto-block apply.
    $this->assertSame('warning', $findings[1]['severity']);
  }

  /**
   * Returns FALSE from findingsPassed() when any finding is an error.
   */
  public function testFindingsPassedReturnsFalseOnAnyError(): void {
    $this->assertTrue(ContentPreflightAggregator::findingsPassed([]));
    $this->assertTrue(ContentPreflightAggregator::findingsPassed([
      ['code' => 'a', 'message' => 'x', 'severity' => 'warning'],
      ['code' => 'b', 'message' => 'y', 'severity' => 'warning'],
    ]));
    $this->assertFalse(ContentPreflightAggregator::findingsPassed([
      ['code' => 'a', 'message' => 'x', 'severity' => 'warning'],
      ['code' => 'b', 'message' => 'y', 'severity' => 'error'],
    ]));
  }

  /**
   * Builds a preflight check stub that returns the given findings.
   *
   * @param list<array{code: string, message: string, severity: string}> $findings
   *   The findings the stub check should return.
   */
  private function checkReturning(array $findings): ContentPreflightInterface {
    return new class($findings) implements ContentPreflightInterface {

      public function __construct(private array $findings) {}

      /**
       * {@inheritdoc}
       */
      public function check(PackageReaderInterface $reader): array {
        return $this->findings;
      }

    };
  }

}
