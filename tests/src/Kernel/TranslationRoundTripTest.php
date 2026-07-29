<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel;

use Drupal\content_graph\Import\EntityApplierInterface;
use Drupal\content_graph\Import\ImportPlanItem;
use Drupal\content_graph\Import\PlanItemStatus;
use Drupal\content_graph\Package\ContentEntitySerializerInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * End-to-end round-trip for translatable entities.
 *
 * The serializer captures non-default translations into a per-langcode
 * map under `translations`. The applier reads that map and replays each
 * translation via addTranslation()/getTranslation() with per-language
 * field overrides. This test asserts the loop is intact: an EN+FR+ES node
 * serialized, wiped, and re-applied lands with all three translations
 * carrying their original per-language values.
 *
 * The shared (non-translatable) field — `uid` here — must NOT duplicate
 * across translation blocks: Drupal stores it once on the entity and the
 * serializer should respect that.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class TranslationRoundTripTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'content_translation',
    'field',
    'filter',
    'language',
    'node',
    'system',
    'text',
    'user',
  ];

  /**
   * The content entity serializer under test.
   */
  private ContentEntitySerializerInterface $serializer;

  /**
   * The entity applier under test.
   */
  private EntityApplierInterface $applier;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('configurable_language');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['field', 'filter', 'language', 'node', 'system']);

    ConfigurableLanguage::createFromLangcode('fr')->save();
    ConfigurableLanguage::createFromLangcode('es')->save();

    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->container->get('content_translation.manager')
      ->setEnabled('node', 'article', TRUE);

    $this->serializer = $this->container->get(ContentEntitySerializerInterface::class);
    $this->applier = $this->container->get(EntityApplierInterface::class);
  }

  /**
   * Serialized translations round-trip into a freshly-created entity.
   *
   * EN is the default translation; FR and ES land as addTranslation calls
   * during apply. Verifies UUID continuity, langcode preservation, and
   * per-language title values.
   */
  public function testThreeLanguageNodeRoundTripsThroughApplier(): void {
    $author = User::create(['name' => 'roundtrip author', 'status' => 1]);
    $author->save();

    $source = Node::create([
      'type' => 'article',
      'title' => 'english title',
      'uid' => $author->id(),
      'status' => 1,
      'langcode' => 'en',
    ]);
    $source->save();
    $source = Node::load($source->id());
    $source->addTranslation('fr', ['title' => 'titre français'])->save();
    $source = Node::load($source->id());
    $source->addTranslation('es', ['title' => 'título español'])->save();
    $source = Node::load($source->id());

    $payload = $this->serializer->serialize($source);
    // Sanity: translations block has FR + ES with translatable field only.
    $this->assertArrayHasKey('fr', $payload['translations']);
    $this->assertArrayHasKey('es', $payload['translations']);
    $this->assertArrayHasKey('title', $payload['translations']['fr']['fields']);
    $this->assertArrayHasKey('title', $payload['translations']['es']['fields']);
    $this->assertArrayNotHasKey(
      'uid',
      $payload['translations']['fr']['fields'],
      'Non-translatable fields must stay at the top-level fields block.',
    );

    // Wipe the source, leaving only the author user behind. The applier
    // must reconstruct the entity from the payload alone.
    $sourceUuid = (string) $source->uuid();
    $source->delete();
    $this->assertNull($this->container->get('entity_type.manager')
      ->getStorage('node')
      ->loadByProperties(['uuid' => $sourceUuid])[0] ?? NULL);

    $payload['entity_type'] = 'node';
    $item = new ImportPlanItem('node', $sourceUuid, 'article', PlanItemStatus::Create);
    $result = $this->applier->apply($item, $payload, NULL);
    $this->assertTrue($result->success, $result->errorMessage ?? '');

    $matches = $this->container->get('entity_type.manager')
      ->getStorage('node')
      ->loadByProperties(['uuid' => $sourceUuid]);
    $this->assertCount(1, $matches);
    /** @var \Drupal\node\NodeInterface $applied */
    $applied = reset($matches);

    $this->assertSame('english title', $applied->getTranslation('en')->label());
    $this->assertTrue($applied->hasTranslation('fr'));
    $this->assertSame('titre français', $applied->getTranslation('fr')->label());
    $this->assertTrue($applied->hasTranslation('es'));
    $this->assertSame('título español', $applied->getTranslation('es')->label());
  }

  /**
   * Translations on a non-translatable target produce warnings, not failure.
   *
   * If the target site has translation disabled on the bundle even though
   * the source had translated content, the apply succeeds for the default
   * translation and surfaces per-langcode warnings. Operator can investigate.
   */
  public function testTranslationsOnNonTranslatableTargetWarnRatherThanFail(): void {
    $this->container->get('content_translation.manager')
      ->setEnabled('node', 'article', FALSE);

    $uuid = '99999999-9999-4999-8999-999999999999';
    $payload = [
      'entity_type' => 'node',
      'uuid' => $uuid,
      'bundle' => 'article',
      'langcode' => 'en',
      'fields' => [
        'title' => ['type' => 'string', 'values' => [['value' => 'english only']]],
      ],
      'translations' => [
        'fr' => [
          'langcode' => 'fr',
          'fields' => [
            'title' => ['type' => 'string', 'values' => [['value' => 'never applied']]],
          ],
          'changed' => NULL,
        ],
      ],
    ];
    $item = new ImportPlanItem('node', $uuid, 'article', PlanItemStatus::Create);
    $result = $this->applier->apply($item, $payload, NULL);

    $this->assertTrue($result->success, $result->errorMessage ?? '');
    $this->assertNotEmpty($result->warnings);
    $this->assertStringContainsString('Translation "fr" skipped', implode("\n", $result->warnings));

    $matches = $this->container->get('entity_type.manager')
      ->getStorage('node')
      ->loadByProperties(['uuid' => $uuid]);
    /** @var \Drupal\node\NodeInterface $applied */
    $applied = reset($matches);
    $this->assertFalse($applied->hasTranslation('fr'), 'FR translation must not exist when the bundle is not translatable.');
  }

}
