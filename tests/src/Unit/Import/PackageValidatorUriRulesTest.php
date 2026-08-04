<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Unit\Import;

use Drupal\content_graph\Import\PackageValidator;
use Drupal\content_graph\Package\PackageChecksumInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the validator's uri rules and asset-manifest checks.
 *
 * Deliberately a unit test. Both rules are pure string reasoning over a
 * decoded payload, so a kernel test would cost roughly 3s to prove what
 * costs 7ms here.
 *
 * Two gaps this covers. A File entity's `uri` names where its bytes live,
 * but it was validated with the same permissive rules as a link field, so
 * a File payload carrying `https://…` passed and produced an entity
 * pointing at storage that does not exist. And assets.json was never
 * validated at all: validation walked entity payloads while the applier
 * writes to the uri from the manifest, so the one value that decides
 * where bytes land was the one value nothing inspected.
 */
#[Group('content_graph')]
final class PackageValidatorUriRulesTest extends TestCase {

  /**
   * A File entity's uri must be a managed stream, not a link scheme.
   */
  #[DataProvider('fileUriCases')]
  public function testFileEntityUriMustBeStorageStream(string $uri, bool $expectedSafe): void {
    $unsafe = $this->collectUnsafeUris([
      'entity_type' => 'file',
      'fields' => ['uri' => ['values' => [['value' => $uri]]]],
    ]);

    $this->assertSame($expectedSafe, $unsafe === [], sprintf('uri %s', $uri));
  }

  /**
   * Cases for the File entity uri rule.
   *
   * @return array<string, array{0: string, 1: bool}>
   *   Uri and whether it should be accepted.
   */
  public static function fileUriCases(): array {
    return [
      'public stream' => ['public://images/photo.jpg', TRUE],
      'private stream' => ['private://docs/report.pdf', TRUE],
      'temporary stream' => ['temporary://scratch.txt', TRUE],
      // The gap: allowed for links, wrong for file storage.
      'https url' => ['https://example.com/photo.jpg', FALSE],
      'http url' => ['http://example.com/photo.jpg', FALSE],
      'mailto' => ['mailto:someone@example.com', FALSE],
      'internal path' => ['internal:/node/1', FALSE],
      'entity uri' => ['entity:node/1', FALSE],
      'absolute path' => ['/etc/passwd', FALSE],
      'php wrapper' => ['php://filter/read=convert.base64-encode/resource=x', FALSE],
      'traversal' => ['public://../../escaped.txt', FALSE],
      'bare scheme' => ['public://', FALSE],
      'empty' => ['', FALSE],
    ];
  }

  /**
   * A link field keeps the permissive rules a link needs.
   *
   * Without this the stricter file rule could have been applied to
   * everything, which would reject ordinary link content.
   */
  public function testLinkFieldStillAcceptsWebSchemes(): void {
    $unsafe = $this->collectUnsafeUris([
      'entity_type' => 'node',
      'fields' => [
        'field_link' => [
          'values' => [
            ['uri' => 'https://example.com'],
            ['uri' => 'mailto:someone@example.com'],
            ['uri' => 'internal:/node/1'],
            ['uri' => 'entity:node/1'],
          ],
        ],
      ],
    ]);

    $this->assertSame([], $unsafe);
  }

  /**
   * A non-file entity with a field named `uri` is not held to the file rule.
   */
  public function testNonFileEntityWithUriFieldIsUnaffected(): void {
    $unsafe = $this->collectUnsafeUris([
      'entity_type' => 'node',
      'fields' => ['uri' => ['values' => [['value' => 'https://example.com']]]],
    ]);

    $this->assertSame([], $unsafe);
  }

  /**
   * Malformed asset manifest rows are reported.
   */
  #[DataProvider('assetManifestCases')]
  public function testAssetManifestRowsAreValidated(?array $manifest, int $expectedProblems): void {
    $this->assertCount($expectedProblems, $this->validateAssetsManifest($manifest));
  }

  /**
   * Cases for the assets.json rules.
   *
   * @return array<string, array{0: array|null, 1: int}>
   *   Manifest and how many problems it should produce.
   */
  public static function assetManifestCases(): array {
    $good = [
      'file_uuid' => 'aaaaaaaa-1111-4222-8333-444444444444',
      'uri' => 'public://images/photo.jpg',
      'sha256' => str_repeat('a', 64),
    ];
    return [
      'no manifest at all' => [NULL, 0],
      'well formed' => [['assets' => [$good]], 0],
      'assets key missing' => [[], 1],
      'assets not a list' => [['assets' => 'nope'], 1],
      'row not an object' => [['assets' => ['nope']], 1],
      // The destination that mattered and was never checked.
      'absolute path destination' => [['assets' => [['uri' => '/etc/cron.d/x'] + $good]], 1],
      'traversal destination' => [['assets' => [['uri' => 'public://../../x'] + $good]], 1],
      'http destination' => [['assets' => [['uri' => 'https://evil/x'] + $good]], 1],
      'missing uri' => [['assets' => [array_diff_key($good, ['uri' => 1])]], 1],
      'malformed sha' => [['assets' => [['sha256' => 'short'] + $good]], 1],
      'uppercase sha' => [['assets' => [['sha256' => str_repeat('A', 64)] + $good]], 1],
      'missing file_uuid' => [['assets' => [array_diff_key($good, ['file_uuid' => 1])]], 1],
      'several problems in one row' => [['assets' => [['uri' => '/etc/x', 'sha256' => 'bad', 'file_uuid' => '']]], 3],
      // Ambiguous: the applier takes the first match, so which row wins
      // would depend on manifest order.
      'duplicate file_uuid' => [['assets' => [$good, $good]], 1],
      'duplicate with a different destination' => [
        ['assets' => [$good, ['uri' => 'public://elsewhere/other.jpg'] + $good]],
        1,
      ],
      'two distinct files are fine' => [
        ['assets' => [$good, ['file_uuid' => 'bbbbbbbb-2222-4333-8444-555555555555'] + $good]],
        0,
      ],
    ];
  }

  /**
   * Helper: reaches the private uri collector.
   */
  private function collectUnsafeUris(array $payload): array {
    return $this->invoke('collectUnsafeUris', [$payload]);
  }

  /**
   * Helper: reaches the private manifest validator.
   */
  private function validateAssetsManifest(?array $manifest): array {
    return $this->invoke('validateAssetsManifest', [$manifest]);
  }

  /**
   * Helper: calls a private method on a real validator instance.
   *
   * Both rules are private because nothing outside the validator should
   * call them, and the alternative to reflection here is a kernel test
   * building a whole package to reach two pure functions.
   */
  private function invoke(string $method, array $args): array {
    $validator = new PackageValidator($this->createMock(PackageChecksumInterface::class));
    $ref = new \ReflectionMethod($validator, $method);
    $ref->setAccessible(TRUE);
    return $ref->invokeArgs($validator, $args);
  }

}
