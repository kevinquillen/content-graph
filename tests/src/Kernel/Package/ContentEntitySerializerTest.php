<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Package;

use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\content_graph\Package\ContentEntitySerializer;
use Drupal\content_graph\Package\ContentEntitySerializerInterface;
use Drupal\content_graph\SensitiveFieldRedactor;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests ContentEntitySerializer output for package-bound payloads.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class ContentEntitySerializerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'field',
    'filter',
    'node',
    'system',
    'taxonomy',
    'text',
    'user',
  ];

  /**
   * The content entity serializer under test.
   */
  private ContentEntitySerializerInterface $serializer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['field', 'filter', 'node', 'system']);
    $this->serializer = $this->container->get(ContentEntitySerializerInterface::class);
  }

  /**
   * Reference fields must emit target UUIDs, not local target IDs.
   */
  public function testReferenceFieldsCarryTargetUuids(): void {
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->createEntityReferenceField('node', 'article', 'field_tags', 'taxonomy_term');

    $author = User::create(['name' => 'serializer author', 'status' => 1]);
    $author->save();
    $term = Term::create(['vid' => 'tags', 'name' => 'serializer tag']);
    $term->save();
    $node = Node::create([
      'type' => 'article',
      'title' => 'serializer node',
      'uid' => $author->id(),
      'status' => 1,
      'field_tags' => ['target_id' => $term->id()],
    ]);
    $node->save();

    $payload = $this->serializer->serialize($node);

    $this->assertSame(ContentEntitySerializer::SCHEMA, $payload['schema']);
    $this->assertSame('node', $payload['entity_type']);
    $this->assertSame('article', $payload['bundle']);
    $this->assertSame((string) $node->uuid(), $payload['uuid']);

    $tags = $payload['fields']['field_tags']['values'];
    $this->assertCount(1, $tags);
    $this->assertSame('taxonomy_term', $tags[0]['target_entity_type']);
    $this->assertSame((string) $term->uuid(), $tags[0]['target_uuid']);
    $this->assertArrayNotHasKey('target_id', $tags[0], 'Local target_id must not leak into the package payload.');
    $this->assertArrayNotHasKey('target_revision_id', $tags[0], 'Local revision IDs do not transfer between sites.');

    $uid = $payload['fields']['uid']['values'];
    $this->assertSame((string) $author->uuid(), $uid[0]['target_uuid']);
  }

  /**
   * Formatted text fields must carry their text format, not just the value.
   *
   * The format is stored data and no part of the import path can rebuild it.
   * When it was stripped the target stored a NULL format, check_markup() fell
   * back to plain_text, and imported rich text rendered as escaped HTML tags.
   */
  public function testFormattedTextFieldsCarryTheirFormat(): void {
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    FieldStorageConfig::create([
      'entity_type' => 'node',
      'field_name' => 'field_rich_text',
      'type' => 'text_long',
    ])->save();
    FieldConfig::create([
      'entity_type' => 'node',
      'bundle' => 'article',
      'field_name' => 'field_rich_text',
      'label' => 'Rich text',
    ])->save();

    $node = Node::create([
      'type' => 'article',
      'title' => 'formatted text node',
      'status' => 1,
      'field_rich_text' => [
        'value' => '<p>New content</p>',
        'format' => 'full_html',
      ],
    ]);
    $node->save();

    $values = $this->serializer->serialize($node)['fields']['field_rich_text']['values'];

    $this->assertSame('<p>New content</p>', $values[0]['value']);
    $this->assertSame('full_html', $values[0]['format'], 'The text format must survive serialization.');
    $this->assertArrayNotHasKey('processed', $values[0], 'The computed processed property must not ship.');
  }

  /**
   * The `pass` field on user entities must never appear in package payloads.
   *
   * Even the hashed form is sensitive — leaked phpass output is offline
   * crackable. This is the canonical sensitive-field redaction case.
   */
  public function testUserPasswordHashIsRedacted(): void {
    $user = User::create([
      'name' => 'redacted user',
      'mail' => 'redacted@example.test',
      'pass' => 'plain-text-source-pass-not-stored',
      'status' => 1,
    ]);
    $user->save();

    $payload = $this->serializer->serialize($user);

    $this->assertArrayHasKey('pass', $payload['fields']);
    $this->assertSame(
      SensitiveFieldRedactor::PLACEHOLDER,
      $payload['fields']['pass']['values'],
      'Hashed password must be replaced with the redactor placeholder.',
    );
  }

  /**
   * Non-default translations land in the payload as per-langcode field maps.
   *
   * Translatable fields (title) ship under the per-translation `fields`
   * block carrying the non-default-language value. Non-translatable fields
   * (uid, status) do not duplicate per-translation — they stay at the
   * payload's top-level `fields` once.
   */
  public function testNonDefaultTranslationsAreSerializedInline(): void {
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $author = User::create(['name' => 'translator', 'status' => 1]);
    $author->save();
    $this->container->get('module_installer')->install(['language', 'content_translation']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->container->get('content_translation.manager')
      ->setEnabled('node', 'article', TRUE);

    $node = Node::create([
      'type' => 'article',
      'title' => 'default title',
      'uid' => $author->id(),
      'status' => 1,
      'langcode' => 'en',
    ]);
    $node->save();
    $node = Node::load($node->id());
    $node->addTranslation('fr', ['title' => 'titre français'])->save();
    $node = Node::load($node->id());

    $payload = $this->serializer->serialize($node);

    $this->assertArrayHasKey('translations', $payload);
    $this->assertArrayHasKey('fr', $payload['translations']);
    $this->assertSame('fr', $payload['translations']['fr']['langcode']);
    $this->assertSame(
      'titre français',
      $payload['translations']['fr']['fields']['title']['values'][0]['value'],
      'FR translation title must land in the per-translation fields block.',
    );
    $this->assertArrayNotHasKey(
      'uid',
      $payload['translations']['fr']['fields'],
      'Non-translatable fields must not duplicate in per-translation blocks.',
    );
  }

  /**
   * Helper: create an entity_reference field on a bundle.
   */
  private function createEntityReferenceField(string $entity_type, string $bundle, string $field_name, string $target_type): void {
    FieldStorageConfig::create([
      'entity_type' => $entity_type,
      'field_name' => $field_name,
      'type' => 'entity_reference',
      'settings' => ['target_type' => $target_type],
    ])->save();
    FieldConfig::create([
      'entity_type' => $entity_type,
      'bundle' => $bundle,
      'field_name' => $field_name,
      'label' => $field_name,
    ])->save();
  }

}
