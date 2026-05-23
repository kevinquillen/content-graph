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

/**
 * Tests ContentEntitySerializer output for package-bound payloads.
 */
#[Group('content_graph')]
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
   * Translations beyond the default langcode must be flagged, not silently dropped.
   */
  public function testNonDefaultTranslationsAreReportedAsWarnings(): void {
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $author = User::create(['name' => 'translator', 'status' => 1]);
    $author->save();
    $node = Node::create([
      'type' => 'article',
      'title' => 'default title',
      'uid' => $author->id(),
      'status' => 1,
      'langcode' => 'en',
    ]);
    $node->save();
    // Simulate a second translation by adding the langcode language and
    // a translation on the node.
    \Drupal::service('language_manager');
    $this->container->get('module_installer')->install(['language']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $node = Node::load($node->id());
    if (!$node->hasTranslation('fr')) {
      $node->addTranslation('fr', ['title' => 'titre français'])->save();
    }

    $payload = $this->serializer->serialize($node);
    $this->assertContains('fr', $payload['translations']);
    $this->assertNotEmpty($payload['warnings']);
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
