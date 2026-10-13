<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Inventory;

use Drupal\content_graph\Inventory\InventoryGeneratorInterface;
use Drupal\content_graph\Inventory\InventorySection;
use Drupal\Core\Entity\EntityInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the Paragraphs inventory counts what current content uses.
 *
 * It used to count projection rows and edge rows. Edges are kept for
 * every indexed revision of a host, and a paragraph keeps its row after
 * it is removed from its host or its host is deleted, so both counts
 * described history. The fixture holds one of each way that inflates
 * them:
 *
 * - a host with three revisions, so its references are recorded three
 *   times;
 * - a quote paragraph removed in the second revision, which still exists;
 * - a container holding a nested paragraph, which must still count;
 * - a host whose deletion has been processed but not its paragraph's;
 * - a host in the trash.
 *
 * Only the first host's current paragraphs are in use: two text blocks
 * (one of them nested) and the container.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class ParagraphInventoryCountsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'content_graph_paragraphs',
    'entity_reference_revisions',
    'field',
    'file',
    'filter',
    'node',
    'paragraphs',
    'system',
    'text',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('file');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
    ]);
    $this->installConfig(['field', 'filter', 'node', 'system', 'paragraphs']);

    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    foreach (['text_block', 'quote', 'container'] as $type) {
      ParagraphsType::create(['id' => $type, 'label' => $type])->save();
    }
    $this->attachParagraphField('paragraph', 'container', 'field_inner_paragraphs');
    $this->attachParagraphField('node', 'article', 'field_paragraphs');

    $removed = $this->paragraph('quote');
    $kept = $this->paragraph('text_block');
    $nested = $this->paragraph('text_block');
    $container = $this->paragraph('container', ['field_inner_paragraphs' => [$this->reference($nested)]]);

    $host = $this->node('Current host', [$kept, $removed, $container]);
    $host->setNewRevision();
    $host->set('field_paragraphs', [$this->reference($kept), $this->reference($container)]);
    $host->save();
    $host->setNewRevision();
    $host->setTitle('Current host, third revision');
    $host->save();

    $deletedHost = $this->node('Deleted host', [$this->paragraph('text_block')]);
    $trashedHost = $this->node('Trashed host', [$this->paragraph('quote')]);

    $indexer = $this->container->get('content_graph.indexer');
    $storage = $this->container->get('entity_type.manager')->getStorage('paragraph');
    foreach ($storage->loadMultiple() as $paragraph) {
      $indexer->indexKnownRevisions($paragraph);
    }
    foreach ([$host, $deletedHost, $trashedHost] as $node) {
      $indexer->indexKnownRevisions($node);
    }

    // The flags the indexer sets on deletion and on a move to the trash.
    // Setting them is tested elsewhere; this is about what they mean for
    // the report.
    $indexer->deleteEntity('node', (string) $deletedHost->uuid());
    $this->container->get('database')->update('content_graph_entity')
      ->fields(['trashed' => 1])
      ->condition('uuid', (string) $trashedHost->uuid())
      ->execute();
  }

  /**
   * Paragraphs are counted once each, and only when current content uses them.
   */
  public function testParagraphsByTypeCountsOnlyWhatIsInUse(): void {
    $this->assertSame(6, $this->paragraphRows(), 'Precondition: every paragraph keeps its row.');

    $section = $this->section('Paragraphs by type');

    $this->assertSame(['container' => 1, 'text_block' => 2], $this->counts($section));
    $this->assertStringContainsString('3 paragraphs are used by current content, across 2 types. 3 more are indexed but not used', (string) $section->summary);
  }

  /**
   * Host fields are counted per paragraph held, not per revision.
   *
   * The current host has three revisions, so the edge table holds its
   * field_paragraphs references seven times over, plus one for the
   * trashed host. A deleted host's edges go with it.
   */
  public function testHostFieldsAreCountedOncePerParagraphHeld(): void {
    $edges = (int) $this->container->get('database')->select('content_graph_edge', 'e')
      ->condition('source_entity_type', 'node')
      ->condition('field_name', 'field_paragraphs')
      ->countQuery()->execute()->fetchField();
    $this->assertSame(8, $edges, 'Precondition: references are recorded for every revision.');

    $this->assertSame(
      ['node:field_paragraphs' => 2, 'paragraph:field_inner_paragraphs' => 1],
      $this->counts($this->section('Host entity types referencing paragraphs')),
    );
  }

  /**
   * Generates the Paragraphs report and returns one of its sections.
   */
  private function section(string $title): InventorySection {
    foreach ($this->container->get(InventoryGeneratorInterface::class)->generate('paragraphs')->sections as $section) {
      if ($section->title === $title) {
        return $section;
      }
    }

    $this->fail(sprintf('No "%s" section.', $title));
  }

  /**
   * Returns a frequency section's rows as identifier => count.
   *
   * @return array<string, int>
   *   The counts, sorted by identifier.
   */
  private function counts(InventorySection $section): array {
    $counts = [];
    foreach ($section->rows as [$identifier, $count]) {
      $counts[(string) $identifier] = (int) $count;
    }
    ksort($counts);

    return $counts;
  }

  /**
   * Counts the paragraph rows in the projection.
   */
  private function paragraphRows(): int {
    return (int) $this->container->get('database')->select('content_graph_entity', 'e')
      ->condition('entity_type', 'paragraph')
      ->countQuery()->execute()->fetchField();
  }

  /**
   * Creates and saves a paragraph.
   */
  private function paragraph(string $type, array $values = []): Paragraph {
    $paragraph = Paragraph::create(['type' => $type] + $values);
    $paragraph->save();

    return $paragraph;
  }

  /**
   * Creates and saves a published article holding the given paragraphs.
   *
   * @param string $title
   *   The title.
   * @param list<\Drupal\paragraphs\Entity\Paragraph> $paragraphs
   *   The paragraphs, in order.
   */
  private function node(string $title, array $paragraphs): Node {
    $node = Node::create([
      'type' => 'article',
      'title' => $title,
      'status' => 1,
      'field_paragraphs' => array_map($this->reference(...), $paragraphs),
    ]);
    $node->save();

    return $node;
  }

  /**
   * Builds an entity_reference_revisions value for an entity.
   */
  private function reference(EntityInterface $entity): array {
    return ['target_id' => $entity->id(), 'target_revision_id' => $entity->getRevisionId()];
  }

  /**
   * Attaches an unlimited paragraph reference field to a bundle.
   */
  private function attachParagraphField(string $entityType, string $bundle, string $fieldName): void {
    FieldStorageConfig::create([
      'entity_type' => $entityType,
      'field_name' => $fieldName,
      'type' => 'entity_reference_revisions',
      'cardinality' => -1,
      'settings' => ['target_type' => 'paragraph'],
    ])->save();
    FieldConfig::create([
      'entity_type' => $entityType,
      'bundle' => $bundle,
      'field_name' => $fieldName,
      'settings' => ['handler' => 'default:paragraph'],
    ])->save();
  }

}
