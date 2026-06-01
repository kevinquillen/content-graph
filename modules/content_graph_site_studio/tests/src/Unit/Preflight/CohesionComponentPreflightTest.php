<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_site_studio\Unit\Preflight;

use Drupal\content_graph\Package\PackageReaderInterface;
use Drupal\content_graph_site_studio\Preflight\CohesionComponentPreflight;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Covers CohesionComponentPreflight.
 *
 * Pure logic — the preflight just walks payloads and consults the
 * entity-type manager. We stub both for fast unit tests rather than
 * standing up a kernel with cohesion.
 *
 * @covers \Drupal\content_graph_site_studio\Preflight\CohesionComponentPreflight
 */
#[Group('content_graph_site_studio')]
final class CohesionComponentPreflightTest extends TestCase {

  public function testReturnsEmptyWhenCohesionNotInstalled(): void {
    $etm = $this->createMock(EntityTypeManagerInterface::class);
    $etm->method('hasDefinition')->with('cohesion_component')->willReturn(FALSE);

    $preflight = new CohesionComponentPreflight($etm);
    $this->assertSame([], $preflight->check($this->makeReader([])));
  }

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
   * @param list<array{componentId: string}> $components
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
   * @param list<string> $installed
   */
  private function etmWithComponents(array $installed): EntityTypeManagerInterface {
    $etm = $this->createMock(EntityTypeManagerInterface::class);
    $etm->method('hasDefinition')->with('cohesion_component')->willReturn(TRUE);

    $storage = $this->createMock(\Drupal\Core\Entity\EntityStorageInterface::class);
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
   * @param list<array<string, mixed>> $payloads
   */
  private function makeReader(array $payloads): PackageReaderInterface {
    return new class($payloads) implements PackageReaderInterface {
      public function __construct(private array $payloads) {}
      public function open(string $path): void {}
      public function close(): void {}
      public function getManifest(): array { return []; }
      public function getGraph(): array { return []; }
      public function getChecksums(): array { return []; }
      public function getAssetsManifest(): ?array { return NULL; }
      public function iterateEntities(): \Generator {
        foreach ($this->payloads as $i => $payload) {
          yield $i => ['path' => 'entities/x.json', 'payload' => $payload];
        }
      }
      public function listAssetPaths(): array { return []; }
      public function listEntries(): array { return []; }
      public function listEntryStats(): array { return []; }
      public function extractAssetTo(string $packagePath, string $destinationPath): bool { return FALSE; }
      public function openAssetStream(string $packagePath) { return FALSE; }
    };
  }

}
