<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_site_studio\Unit\Preflight;

use Drupal\content_graph\Package\PackageReaderInterface;
use Drupal\content_graph_site_studio\Preflight\CohesionFieldUuidDriftPreflight;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Covers CohesionFieldUuidDriftPreflight.
 */
#[CoversClass(CohesionFieldUuidDriftPreflight::class)]
#[Group('content_graph_site_studio')]
final class CohesionFieldUuidDriftPreflightTest extends TestCase {

  private const COMPONENT_ID = 'cpt_hero';
  private const INSTANCE_UUID = 'aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa';
  private const FIELD_UUID_KNOWN = 'bbbbbbbb-bbbb-4bbb-bbbb-bbbbbbbbbbbb';
  private const FIELD_UUID_DRIFTED = 'cccccccc-cccc-4ccc-cccc-cccccccccccc';

  /**
   * Returns no findings when cohesion_component is not installed.
   */
  public function testNoFindingsWhenCohesionAbsent(): void {
    $etm = $this->createMock(EntityTypeManagerInterface::class);
    $etm->method('hasDefinition')->with('cohesion_component')->willReturn(FALSE);

    $preflight = new CohesionFieldUuidDriftPreflight($etm);
    $this->assertSame([], $preflight->check($this->makeReader([])));
  }

  /**
   * Returns no findings when every content UUID exists on the target.
   */
  public function testNoFindingsWhenAllUuidsMatchTarget(): void {
    $payload = $this->makeLayoutPayload([self::FIELD_UUID_KNOWN]);
    $etm = $this->makeEtmWithComponent(self::COMPONENT_ID, [self::FIELD_UUID_KNOWN]);

    $preflight = new CohesionFieldUuidDriftPreflight($etm);
    $this->assertSame([], $preflight->check($this->makeReader([$payload])));
  }

  /**
   * Emits a warning when a content field UUID is absent on the target.
   */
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

  /**
   * Stays silent when the referenced component is absent on the target.
   */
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
   * Builds a cohesion_layout payload referencing the given field UUIDs.
   *
   * @param list<string> $fieldUuids
   *   Field UUIDs to place in the instance's model.
   *
   * @return array<string, mixed>
   *   A packaged cohesion_layout entity payload.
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
   * Builds an entity-type manager stub returning one component config.
   *
   * @param string $componentId
   *   Machine name of the cohesion_component the storage returns.
   * @param list<string>|null $uuids
   *   List of UUIDs the target's component config should report,
   *   or NULL to simulate the component being absent on target.
   *
   * @return \Drupal\Core\Entity\EntityTypeManagerInterface
   *   The stubbed entity-type manager.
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

        /**
         * Returns the fake component config as an array.
         */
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
        foreach ($this->payloads as $i => $p) {
          yield $i => ['path' => 'entities/x.json', 'payload' => $p];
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
