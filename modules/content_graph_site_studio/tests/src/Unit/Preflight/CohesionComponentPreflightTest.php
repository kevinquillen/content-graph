<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_site_studio\Unit\Preflight;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\content_graph\Package\PackageReaderInterface;
use Drupal\content_graph_site_studio\Preflight\CohesionComponentPreflight;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Covers CohesionComponentPreflight.
 *
 * Pure logic — the preflight just walks payloads and consults the
 * entity-type manager. We stub both for fast unit tests rather than
 * standing up a kernel with cohesion.
 */
#[CoversClass(CohesionComponentPreflight::class)]
#[Group('content_graph_site_studio')]
final class CohesionComponentPreflightTest extends TestCase {

  /**
   * Returns no findings when cohesion_component is not installed.
   */
  public function testReturnsEmptyWhenCohesionNotInstalled(): void {
    $etm = $this->createMock(EntityTypeManagerInterface::class);
    $etm->method('hasDefinition')->with('cohesion_component')->willReturn(FALSE);

    $preflight = new CohesionComponentPreflight($etm);
    $this->assertSame([], $preflight->check($this->makeReader([])));
  }

  /**
   * Returns no findings when every referenced component exists.
   */
  public function testReturnsEmptyWhenAllComponentsExist(): void {
    $etm = $this->etmWithComponents(['cpt_hero', 'cpt_card']);
    $reader = $this->makeReader([
      $this->cohesionLayoutPayload([
        ['componentId' => 'cpt_hero'],
        ['componentId' => 'cpt_card'],
      ]),
    ]);

    $preflight = new CohesionComponentPreflight($etm);
    $this->assertSame([], $preflight->check($reader));
  }

  /**
   * Reports components missing on the target across multiple entities.
   */
  public function testFindsMissingComponentsAcrossEntities(): void {
    $etm = $this->etmWithComponents(['cpt_hero']);
    $reader = $this->makeReader([
      $this->cohesionLayoutPayload([
        ['componentId' => 'cpt_hero'],
        ['componentId' => 'cpt_missing'],
        ['componentId' => 'cpt_missing'],
      ]),
      $this->cohesionLayoutPayload([
        ['componentId' => 'cpt_also_missing'],
      ]),
    ]);

    $preflight = new CohesionComponentPreflight($etm);
    $findings = $preflight->check($reader);
    $codes = array_map(static fn ($f) => $f['code'], $findings);
    $messages = implode(' | ', array_map(static fn ($f) => $f['message'], $findings));

    $this->assertSame(['missing_cohesion_component', 'missing_cohesion_component'], $codes);
    foreach ($findings as $f) {
      $this->assertSame('error', $f['severity']);
    }
    $this->assertStringContainsString('cpt_missing', $messages);
    $this->assertStringContainsString('cpt_also_missing', $messages);
    // Counted twice in source, once in finding.
    $this->assertStringContainsString('2 component instance(s)', $messages);
  }

  /**
   * Only canvas placements are checked, whatever shape their IDs have.
   *
   * The preflight used to pattern-match the whole blob. A componentId key
   * in the mapper was then checked as if placed, and a placed component
   * whose ID fell outside the pattern was skipped, so a component missing
   * from the target went unreported and rendered as nothing.
   */
  public function testChecksCanvasPlacementsOnly(): void {
    $etm = $this->etmWithComponents(['cpt_hero']);
    $jsonValues = json_encode([
      'canvas' => [
        ['uuid' => 'a', 'componentId' => 'cpt_hero'],
        ['uuid' => 'b', 'componentId' => 'cpt-two-col'],
      ],
      'mapper' => ['a' => ['componentId' => 'cpt_not_placed']],
      'model' => [],
    ], JSON_UNESCAPED_SLASHES);
    $reader = $this->makeReader([
      [
        'entity_type' => 'cohesion_layout',
        'fields' => ['json_values' => ['values' => [['value' => $jsonValues]]]],
      ],
    ]);

    $findings = (new CohesionComponentPreflight($etm))->check($reader);

    $this->assertCount(1, $findings);
    $this->assertStringContainsString('"cpt-two-col"', $findings[0]['message']);
  }

  /**
   * Skips entities that carry no json_values field.
   */
  public function testSkipsEntitiesWithoutJsonValues(): void {
    $etm = $this->etmWithComponents([]);
    $reader = $this->makeReader([
      [
        'entity_type' => 'node',
        'fields' => ['title' => ['values' => [['value' => 'hello']]]],
      ],
    ]);

    $preflight = new CohesionComponentPreflight($etm);
    $this->assertSame([], $preflight->check($reader));
  }

  /**
   * Builds a cohesion_layout payload referencing the given components.
   *
   * @param list<array{componentId: string}> $components
   *   Component descriptors, each carrying a componentId machine name.
   *
   * @return array<string, mixed>
   *   A packaged cohesion_layout entity payload.
   */
  private function cohesionLayoutPayload(array $components): array {
    $canvas = array_map(
      static fn ($c) => [
        'uuid' => '11111111-1111-1111-1111-' . str_pad((string) random_int(0, 999999), 12, '0', STR_PAD_LEFT),
        'componentId' => $c['componentId'],
      ],
      $components,
    );
    $jsonValues = json_encode(['canvas' => $canvas, 'model' => []], JSON_UNESCAPED_SLASHES);
    return [
      'entity_type' => 'cohesion_layout',
      'fields' => [
        'json_values' => ['values' => [['value' => $jsonValues]]],
      ],
    ];
  }

  /**
   * Builds an entity-type manager stub with the given components.
   *
   * @param list<string> $installed
   *   Machine names of components that exist on the target site.
   *
   * @return \Drupal\Core\Entity\EntityTypeManagerInterface
   *   The stubbed entity-type manager.
   */
  private function etmWithComponents(array $installed): EntityTypeManagerInterface {
    $etm = $this->createMock(EntityTypeManagerInterface::class);
    $etm->method('hasDefinition')->with('cohesion_component')->willReturn(TRUE);

    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('loadMultiple')
      ->willReturnCallback(static function (?array $ids) use ($installed): array {
        $out = [];
        foreach ($ids ?? [] as $id) {
          if (in_array($id, $installed, TRUE)) {
            $out[$id] = (object) ['id' => $id];
          }
        }
        return $out;
      });
    $etm->method('getStorage')->with('cohesion_component')->willReturn($storage);
    return $etm;
  }

  /**
   * Wraps the given payloads in a PackageReaderInterface stub.
   *
   * @param list<array<string, mixed>> $payloads
   *   Entity payload arrays to yield from iterateEntities().
   *
   * @return \Drupal\content_graph\Package\PackageReaderInterface
   *   The stubbed package reader.
   */
  private function makeReader(array $payloads): PackageReaderInterface {
    return new class($payloads) implements PackageReaderInterface {

      public function __construct(private array $payloads) {}

      /**
       * {@inheritdoc}
       */
      public function open(string $path): void {}

      /**
       * {@inheritdoc}
       */
      public function close(): void {}

      /**
       * {@inheritdoc}
       */
      public function getManifest(): array {
        return [];
      }

      /**
       * {@inheritdoc}
       */
      public function getGraph(): array {
        return [];
      }

      /**
       * {@inheritdoc}
       */
      public function getChecksums(): array {
        return [];
      }

      /**
       * {@inheritdoc}
       */
      public function getAssetsManifest(): ?array {
        return NULL;
      }

      /**
       * {@inheritdoc}
       */
      public function iterateEntities(): \Generator {
        foreach ($this->payloads as $i => $payload) {
          yield $i => ['path' => 'entities/x.json', 'payload' => $payload];
        }
      }

      /**
       * {@inheritdoc}
       */
      public function listAssetPaths(): array {
        return [];
      }

      /**
       * {@inheritdoc}
       */
      public function listEntries(): array {
        return [];
      }

      /**
       * {@inheritdoc}
       */
      public function listEntryStats(): array {
        return [];
      }

      /**
       * {@inheritdoc}
       */
      public function extractAssetTo(string $packagePath, string $destinationPath): bool {
        return FALSE;
      }

      /**
       * {@inheritdoc}
       */
      public function openAssetStream(string $packagePath) {
        return FALSE;
      }

    };
  }

}
