<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_api\Kernel;

use Drupal\content_graph_api\Access\GraphAccessWrapper;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a row's language selects the translation that is read.
 *
 * The projection holds one row per language, but an entity loads in its
 * default translation, so reading fields straight off the loaded object
 * returned English values for every row regardless of the language the row
 * described. Nothing caught it because every other test here is
 * monolingual.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class GraphAccessWrapperTranslationTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'content_graph_api',
    'field',
    'filter',
    'language',
    'node',
    'system',
    'text',
    'user',
  ];

  /**
   * The wrapper under test.
   */
  private GraphAccessWrapper $wrapper;

  /**
   * A node translated into German.
   */
  private Node $node;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['field', 'filter', 'language', 'node', 'system']);
    ConfigurableLanguage::createFromLangcode('de')->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_open',
      'entity_type' => 'node',
      'type' => 'string',
      'translatable' => TRUE,
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_open',
      'entity_type' => 'node',
      'bundle' => 'article',
      'label' => 'Open',
    ])->save();

    $this->createUser();
    $this->node = Node::create([
      'type' => 'article',
      'title' => 'english title',
      'status' => 1,
      'langcode' => 'en',
      'field_open' => 'english value',
    ]);
    $this->node->save();
    $this->node->addTranslation('de', [
      'title' => 'deutscher titel',
      'field_open' => 'deutscher wert',
      'status' => 1,
    ])->save();

    $this->wrapper = $this->container->get('content_graph_api.access_wrapper');
  }

  /**
   * A German row yields German values, not the default translation's.
   */
  public function testRowLanguageSelectsTheTranslationRead(): void {
    $german = $this->fieldsFor('de');
    $english = $this->fieldsFor('en');

    $this->assertSame('deutscher wert', $german['field_open']['values'][0]['value']);
    $this->assertSame('english value', $english['field_open']['values'][0]['value']);
  }

  /**
   * A row naming a language the entity lacks falls back, not fails.
   *
   * The row is stale in that case, and the default translation is the only
   * truthful answer available.
   */
  public function testMissingTranslationFallsBackToTheDefault(): void {
    $fields = $this->fieldsFor('fr');
    $this->assertSame('english value', $fields['field_open']['values'][0]['value']);
  }

  /**
   * Helper: returns the field payload for a row in the given language.
   */
  private function fieldsFor(string $langcode): array {
    $result = $this->wrapper->filterClosure(
      [
        'entities' => [[
          'entity_type' => 'node',
          'uuid' => (string) $this->node->uuid(),
          'bundle' => 'article',
          'langcode' => $langcode,
          'label' => 'row',
          'content_hash' => str_repeat('c', 64),
        ],
        ],
        'edges' => [],
        'missing' => [],
        'cycles' => [],
      ],
      $this->createUser(['access content']),
      new CacheableMetadata(),
      TRUE,
    );
    return $result['entities'][0]['fields'];
  }

}
