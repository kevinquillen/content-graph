<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_canvas\Unit\Preflight;

use Drupal\content_graph\Package\PackageReaderInterface;
use Drupal\content_graph_canvas\Preflight\CanvasComponentVersionPreflight;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Covers CanvasComponentVersionPreflight.
 *
 * @covers \Drupal\content_graph_canvas\Preflight\CanvasComponentVersionPreflight
 */
#[Group('content_graph_canvas')]
final class CanvasComponentVersionPreflightTest extends TestCase {

  private const COMPONENT_ID = 'sdc.haven_theme.heading';

  /**
   * Returns no findings when the Canvas component type is absent.
   */
  public function testReturnsEmptyWhenCanvasNotInstalled(): void {
    $etm = $this->createMock(EntityTypeManagerInterface::class);
    $etm->method('hasDefinition')->with('component')->willReturn(FALSE);

    $preflight = new CanvasComponentVersionPreflight($etm);
    $this->assertSame([], $preflight->check($this->makeReader([])));
  }

  /**
   * Returns no findings when props and version match the target.
   */
  public function testCleanPassWhenPropsAndVersionMatch(): void {
    $payload = $this->makeCanvasPagePayload([
      [
        'component_id' => self::COMPONENT_ID,
        'component_version' => 'abc123',
        'inputs' => ['heading' => 'Hi', 'body' => 'There'],
      ],
    ]);
    $etm = $this->makeEtm(self::COMPONENT_ID, ['heading', 'body'], 'abc123');

    $preflight = new CanvasComponentVersionPreflight($etm);
    $this->assertSame([], $preflight->check($this->makeReader([$payload])));
  }

  /**
   * Flags input props not declared by the target Component config.
   */
  public function testUnknownPropFinding(): void {
    $payload = $this->makeCanvasPagePayload([
      [
        'component_id' => self::COMPONENT_ID,
        'component_version' => 'abc123',
        'inputs' => ['heading' => 'Hi', 'extinct_prop' => 1],
      ],
    ]);
    $etm = $this->makeEtm(self::COMPONENT_ID, ['heading', 'body'], 'abc123');

    $preflight = new CanvasComponentVersionPreflight($etm);
    $findings = $preflight->check($this->makeReader([$payload]));
    $this->assertCount(1, $findings);
    $this->assertSame('canvas_component_unknown_props', $findings[0]['code']);
    $this->assertSame('warning', $findings[0]['severity']);
    $this->assertStringContainsString('extinct_prop', $findings[0]['message']);
  }

  /**
   * Flags a component-version-hash mismatch against the target.
   */
  public function testVersionDriftFinding(): void {
    $payload = $this->makeCanvasPagePayload([
      ['component_id' => self::COMPONENT_ID, 'component_version' => 'older-hash', 'inputs' => ['heading' => 'Hi']],
    ]);
    $etm = $this->makeEtm(self::COMPONENT_ID, ['heading'], 'newer-hash');

    $preflight = new CanvasComponentVersionPreflight($etm);
    $findings = $preflight->check($this->makeReader([$payload]));
    $this->assertCount(1, $findings);
    $this->assertSame('canvas_component_version_drift', $findings[0]['code']);
    $this->assertSame('warning', $findings[0]['severity']);
    $this->assertStringContainsString('older-hash', $findings[0]['message']);
    $this->assertStringContainsString('newer-hash', $findings[0]['message']);
  }

  /**
   * Parses inputs supplied as a JSON string before comparing props.
   */
  public function testJsonInputsAreParsedFromString(): void {
    $payload = $this->makeCanvasPagePayload([
      [
        'component_id' => self::COMPONENT_ID,
        'component_version' => 'v',
        'inputs' => json_encode(['heading' => 'a', 'extinct_prop' => 1]),
      ],
    ]);
    $etm = $this->makeEtm(self::COMPONENT_ID, ['heading'], 'v');

    $preflight = new CanvasComponentVersionPreflight($etm);
    $findings = $preflight->check($this->makeReader([$payload]));
    $this->assertCount(1, $findings);
    $this->assertSame('canvas_component_unknown_props', $findings[0]['code']);
  }

  /**
   * Reports an error when the target has no such Component config.
   *
   * Previously skipped, on the reasoning that core's config validation
   * would report it. It does not: component_id sits in a JSON column
   * that is never checked against live config. Left unreported the
   * apply succeeded and the page rendered empty, which a real
   * cross-site plan demonstrated against a target holding none of the
   * source theme's components.
   */
  public function testReportsMissingTargetComponentAsError(): void {
    $payload = $this->makeCanvasPagePayload([
      ['component_id' => self::COMPONENT_ID, 'component_version' => 'v', 'inputs' => ['foo' => 1]],
    ]);
    $etm = $this->makeEtm(self::COMPONENT_ID, NULL, NULL);

    $preflight = new CanvasComponentVersionPreflight($etm);
    $findings = $preflight->check($this->makeReader([$payload]));

    $this->assertCount(1, $findings);
    $this->assertSame('canvas_component_missing', $findings[0]['code']);
    $this->assertSame('error', $findings[0]['severity']);
    $this->assertStringContainsString(self::COMPONENT_ID, $findings[0]['message']);
  }

  /**
   * Builds a canvas_page package payload wrapping the given items.
   *
   * @param list<array<string, mixed>> $items
   *   Component-tree item arrays to embed under the components field.
   */
  private function makeCanvasPagePayload(array $items): array {
    return [
      'entity_type' => 'canvas_page',
      'fields' => [
        'components' => ['values' => $items],
      ],
    ];
  }

  /**
   * Builds a mocked entity type manager for one target Component config.
   *
   * @param string $componentId
   *   The component config id the storage should respond to.
   * @param list<string>|null $propNames
   *   Prop names declared by target's Component config, or NULL to
   *   simulate the component missing entirely.
   * @param string|null $activeVersion
   *   Active-version hash to record on the stub, or NULL to omit it.
   */
  private function makeEtm(string $componentId, ?array $propNames, ?string $activeVersion): EntityTypeManagerInterface {
    $etm = $this->createMock(EntityTypeManagerInterface::class);
    $etm->method('hasDefinition')->with('component')->willReturn(TRUE);

    $storage = $this->createMock(EntityStorageInterface::class);
    if ($propNames === NULL) {
      $storage->method('load')->with($componentId)->willReturn(NULL);
    }
    else {
      $propDefs = [];
      foreach ($propNames as $p) {
        $propDefs[$p] = ['field_type' => 'string'];
      }
      $config = new class($propDefs, $activeVersion) {

        public function __construct(private array $propDefs, private ?string $version) {}

        /**
         * Returns the stubbed Component config as an array.
         */
        public function toArray(): array {
          $active = ['settings' => ['prop_field_definitions' => $this->propDefs]];
          if ($this->version !== NULL) {
            $active['id'] = $this->version;
          }
          return ['versioned_properties' => ['active' => $active]];
        }

      };
      $storage->method('load')->with($componentId)->willReturn($config);
    }
    $etm->method('getStorage')->with('component')->willReturn($storage);
    return $etm;
  }

  /**
   * Builds a package reader that yields the given entity payloads.
   *
   * @param list<array<string, mixed>> $payloads
   *   Entity payload arrays the reader should iterate over.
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
