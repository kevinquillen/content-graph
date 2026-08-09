<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Import;

use Drupal\content_graph\Import\PayloadDiff;
use Drupal\content_graph\Import\PayloadDifferInterface;
use Drupal\content_graph\Package\ContentEntitySerializerInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers reporting which fields a package would change.
 *
 * A conflict says the target diverged without saying how, which is what
 * makes it read as rigid: resolving one means opening two revisions and
 * comparing them by eye. This is the report that removes that step.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class PayloadDifferTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'field',
    'filter',
    'node',
    'system',
    'text',
    'user',
  ];

  /**
   * The differ under test.
   */
  private PayloadDifferInterface $differ;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['field', 'filter', 'node', 'system']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();

    $this->differ = $this->container->get(PayloadDifferInterface::class);
  }

  /**
   * Two sides holding the same content report nothing.
   */
  public function testIdenticalPayloadsHaveNoDifferences(): void {
    $node = $this->createNode('unchanged');

    $this->assertSame(
      [],
      $this->differ->diff($this->serialize($node), $node),
      'An entity does not differ from itself.',
    );
  }

  /**
   * A changed field is reported with both sides' values.
   *
   * Both values, because a reviewer deciding which to keep needs to see
   * what they are choosing between — and because the accept/reject
   * decisions this is a prerequisite for need the value to write back.
   */
  public function testChangedFieldReportsBothValues(): void {
    $node = $this->createNode('packaged title');
    $payload = $this->serialize($node);

    $node->setTitle('target title')->save();

    $difference = $this->differenceFor($this->differ->diff($payload, $node), 'title');

    $this->assertNotNull($difference, 'A changed title has to be reported.');
    $this->assertSame(PayloadDiff::CHANGED, $difference->kind);
    $this->assertStringContainsString('packaged title', json_encode($difference->packaged));
    $this->assertStringContainsString('target title', json_encode($difference->target));
    $this->assertTrue($difference->affectsHash, 'The title is part of what the hash covers.');
  }

  /**
   * A field only one side holds is reported as added or removed.
   */
  public function testFieldPresentOnOneSideOnly(): void {
    $node = $this->createNode('one sided');
    $payload = $this->serialize($node);

    // Drop a field from the package, which is what an older source that
    // did not have it would produce.
    unset($payload['fields']['title']);
    $differences = $this->differ->diff($payload, $node);

    $difference = $this->differenceFor($differences, 'title');
    $this->assertNotNull($difference);
    $this->assertSame(
      PayloadDiff::REMOVED,
      $difference->kind,
      'The target holds it and the package does not.',
    );
    $this->assertNull($difference->packaged);
  }

  /**
   * Fields outside the content hash are reported but marked.
   *
   * `changed` moves on every save, so it differs constantly without having
   * caused the conflict. Hiding it would suppress a real difference;
   * leaving it unmarked would bury the one that matters among the noise.
   */
  public function testFieldsOutsideTheHashAreMarked(): void {
    $node = $this->createNode('timestamps');
    $payload = $this->serialize($node);

    $payload['fields']['changed']['values'] = [['value' => '1']];
    $payload['fields']['title']['values'] = [['value' => 'different']];

    $differences = $this->differ->diff($payload, $node);

    $changed = $this->differenceFor($differences, 'changed');
    $title = $this->differenceFor($differences, 'title');

    $this->assertNotNull($changed, 'It is still reported.');
    $this->assertFalse($changed->affectsHash, 'But marked as not what caused the conflict.');
    $this->assertTrue($title->affectsHash);

    $this->assertSame(
      'title',
      $differences[0]->fieldName,
      'Hash-affecting differences sort first, so the useful one leads.',
    );
  }

  /**
   * A redacted field is reported as unchecked rather than as identical.
   *
   * Both sides hold the same placeholder whatever the underlying values
   * are, so equality there proves nothing and claiming it would mislead.
   */
  public function testRedactedFieldsAreFlaggedRatherThanCompared(): void {
    $node = $this->createNode('redacted');
    $payload = $this->serialize($node);
    $payload['fields']['title']['values'] = '***redacted***';

    $difference = $this->differenceFor($this->differ->diff($payload, $node), 'title');

    $this->assertNotNull($difference);
    $this->assertTrue(
      $difference->redacted,
      'The field has to read as skipped, not as verified equal.',
    );
  }

  /**
   * Stored form truncates values so a body field cannot bloat the report.
   *
   * The plan detail is written into the import log as JSON, and a long
   * text field would fill the column without being readable in a table.
   */
  public function testStoredFormTruncatesLongValues(): void {
    $difference = new PayloadDiff(
      fieldName: 'body',
      kind: PayloadDiff::CHANGED,
      packaged: str_repeat('a', 2000),
      target: 'short',
    );

    $stored = $difference->toArray(100);

    $this->assertSame(100, mb_strlen((string) $stored['packaged']));
    $this->assertStringEndsWith('…', (string) $stored['packaged']);
    $this->assertSame('short', $stored['target'], 'Short values are untouched.');
  }

  /**
   * Helper: creates and saves an article.
   */
  private function createNode(string $title): Node {
    $author = User::create(['name' => 'differ author ' . $title, 'status' => 1]);
    $author->save();

    $node = Node::create([
      'type' => 'article',
      'title' => $title,
      'uid' => $author->id(),
      'status' => 1,
    ]);
    $node->save();

    return $node;
  }

  /**
   * Helper: the payload a package would carry for an entity.
   *
   * @return array<string, mixed>
   *   The serialized payload.
   */
  private function serialize(Node $node): array {
    return $this->container->get(ContentEntitySerializerInterface::class)->serialize($node);
  }

  /**
   * Helper: one named difference from a result set, or NULL.
   *
   * @param list<\Drupal\content_graph\Import\PayloadDiff> $differences
   *   The reported differences.
   * @param string $fieldName
   *   The field to look for.
   */
  private function differenceFor(array $differences, string $fieldName): ?PayloadDiff {
    foreach ($differences as $difference) {
      if ($difference->fieldName === $fieldName) {
        return $difference;
      }
    }

    return NULL;
  }

}
