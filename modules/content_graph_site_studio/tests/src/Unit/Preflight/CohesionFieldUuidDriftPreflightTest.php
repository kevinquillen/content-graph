<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_site_studio\Unit\Preflight;

use Drupal\content_graph\Package\PackageReaderInterface;
use Drupal\content_graph_site_studio\Preflight\CohesionFieldUuidDriftPreflight;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Covers CohesionFieldUuidDriftPreflight.
 *
 * @covers \Drupal\content_graph_site_studio\Preflight\CohesionFieldUuidDriftPreflight
 */
#[Group('content_graph_site_studio')]
final class CohesionFieldUuidDriftPreflightTest extends TestCase {

  private const COMPONENT_ID = 'cpt_hero';
  private const INSTANCE_UUID = 'aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa';
  private const FIELD_UUID_KNOWN = 'bbbbbbbb-bbbb-4bbb-bbbb-bbbbbbbbbbbb';
  private const FIELD_UUID_DRIFTED = 'cccccccc-cccc-4ccc-cccc-cccccccccccc';

  public function testNoFindingsWhenCohesionAbsent(): void {
    $etm = $this->createMock(EntityTypeManagerInterface::class);
    $etm->method('hasDefinition')->with('cohesion_component')->willReturn(FALSE);

    $preflight = new CohesionFieldUuidDriftPreflight($etm);
    $this->assertSame([], $preflight->check($this->makeReader([])));
  }

  public function testNoFindingsWhenAllUuidsMatchTarget(): void {
    $payload = $this->makeLayoutPayload([self::FIELD_UUID_KNOWN]);
    $etm = $this->makeEtmWithComponent(self::COMPONENT_ID, [self::FIELD_UUID_KNOWN]);

    $preflight = new CohesionFieldUuidDriftPreflight($etm);
    $this->assertSame([], $preflight->check($this->makeReader([$payload])));
  }

  public function testWarningEmittedWhenFieldUuidNotInTarget(): void {
    $payload = $this->makeLayoutPayload([self::FIELD_UUID_KNOWN, self::FIELD_UUID_DRIFTED]);
    // Target only knows the first UUID — the drifted one is unseen.
    $etm = $this->makeEtmWithComponent(self::COMPONENT_ID, [self::FIELD_UUID_KNOWN]);

    $preflight = new CohesionFieldUuidDriftPreflight($etm);
    $findings = $preflight->check($this->makeReader([$payload]));
    $this->assertCount(1, $findings);
    $this->assertSame('cohesion_field_uuid_drift', $findings[0]['code']);
    $this->assertSame('warning', $findings[0]['severity']);
    $this->assertStringContainsString(self::COMPONENT_ID, $findings[0]['message']);
  }

  public function testSilentWhenTargetComponentMissing(): void {
    $payload = $this->makeLayoutPayload([self::FIELD_UUID_DRIFTED]);
    // Component not in target — the componentId preflight handles
    // that case; this preflight should NOT pile on with a drift
    // warning.
    $etm = $this->makeEtmWithComponent(self::COMPONENT_ID, NULL);

    $preflight = new CohesionFieldUuidDriftPreflight($etm);
    $this->assertSame([], $preflight->check($this->makeReader([$payload])));
  }

  /**
   * @param list<string> $fieldUuids
   */
  private function makeLayoutPayload(array $fieldUuids): array {
    $model = [self::INSTANCE_UUID => []];
    foreach ($fieldUuids as $uuid) {
      $model[self::INSTANCE_UUID][$uuid] = ['value' => 'whatever'];
    }
    $jsonValues = json_encode([
      'canvas' => [
        ['uuid' => self::INSTANCE_UUID, 'componentId' => self::COMPONENT_ID],
      ],
      'model' => $model,
    ], JSON_UNESCAPED_SLASHES);
    return [
      'entity_type' => 'cohesion_layout',
      'fields' => ['json_values' => ['values' => [['value' => $jsonValues]]]],
    ];
  }

  /**
   * @param list<string>|null $uuids
   *   List of UUIDs the target's component config should report,
   *   or NULL to simulate the component being absent on target.
   */
  private function makeEtmWithComponent(string $componentId, ?array $uuids): EntityTypeManagerInterface {
    $etm = $this->createMock(EntityTypeManagerInterface::class);
    $etm->method('hasDefinition')->with('cohesion_component')->willReturn(TRUE);

    $storage = $this->createMock(EntityStorageInterface::class);
    if ($uuids === NULL) {
      $storage->method('load')->with($componentId)->willReturn(NULL);
    }
    else {
      // Build a fake config object whose toArray() returns the UUIDs.
      $config = new class($uuids) {
        public function __construct(private array $uuids) {}
        public function toArray(): array {
          return ['uuids' => $this->uuids];
        }
      };
      $storage->method('load')->with($componentId)->willReturn($config);
    }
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
        foreach ($this->payloads as $i => $p) {
          yield $i => ['path' => 'entities/x.json', 'payload' => $p];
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
