<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Import;

use Drupal\content_graph\Import\ImportPlannerInterface;
use Drupal\content_graph\Import\PlanItemStatus;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that an occupied entity ID is caught by the plan, not by the DB.
 *
 * Packages carry the source entity's ID and the applier writes it, which
 * is deliberate: config that references an entity by ID, Views filters
 * especially, breaks the moment two environments allocate IDs
 * independently, so preserving the source ID is what keeps them aligned.
 *
 * The cost is that an ID already used on the target by unrelated content
 * cannot be written. Left undetected that surfaced as a database integrity
 * error partway through an apply, naming a constraint rather than the
 * content, after some of the package had already been written. The planner
 * now reports it alongside every other problem before anything is written.
 *
 * Taxonomy is the realistic case, which is why it is used here. Terms are
 * authored in one place and copied downward precisely so their IDs never
 * diverge; a collision means that discipline has already been broken
 * somewhere, and the operator needs to be told rather than handed a
 * constraint violation.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class IdCollisionTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'field',
    'filter',
    'system',
    'taxonomy',
    'text',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('taxonomy_term');
    $this->installConfig(['field', 'filter', 'system', 'taxonomy']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
      'content_graph_import_log',
    ]);
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
  }

  /**
   * An ID held by a different entity is reported, not attempted.
   */
  public function testOccupiedIdIsReportedAsCollision(): void {
    $package = $this->packageTermThenReplaceItWithAnImposter();

    $plan = $this->container->get(ImportPlannerInterface::class)->plan($package);
    $item = $this->itemFor($plan, 'taxonomy_term');

    $this->assertSame(PlanItemStatus::IdCollision, $item->status);
    $this->assertTrue($item->status->isBlocking(), 'A collision must stop the apply.');
    $this->assertStringContainsString('already used on this site', (string) $item->reason);
    $this->assertSame('1', $item->detail['id'] ?? NULL);

    // The occupying entity is named, not just its uuid. Resolving a
    // collision starts with knowing what is squatting the ID, and a
    // bare uuid means the operator's next step is a database query.
    $this->assertStringContainsString('unrelated local term', (string) $item->reason);
    $this->assertSame('unrelated local term', $item->detail['target_label'] ?? NULL);
  }

  /**
   * A free ID plans as an ordinary create.
   *
   * Guards the check against reporting a collision on every create, which
   * would block all imports and still pass the test above.
   */
  public function testFreeIdPlansAsCreate(): void {
    $term = Term::create(['vid' => 'tags', 'name' => 'travelling term']);
    $term->save();
    $uuid = (string) $term->uuid();
    $package = $this->buildPackage($uuid);

    // Remove it entirely, leaving its ID free.
    $term->delete();

    $plan = $this->container->get(ImportPlannerInterface::class)->plan($package);
    $this->assertSame(PlanItemStatus::Create, $this->itemFor($plan, 'taxonomy_term')->status);
    unlink($package);
  }

  /**
   * The same entity by uuid is not mistaken for a collision.
   *
   * It already owns that ID, so this path must stay a revision rather than
   * being blocked by its own presence.
   */
  public function testSameEntityIsNotCollision(): void {
    $term = Term::create(['vid' => 'tags', 'name' => 'unchanged term']);
    $term->save();
    $package = $this->buildPackage((string) $term->uuid());

    $plan = $this->container->get(ImportPlannerInterface::class)->plan($package);
    $this->assertNotSame(
      PlanItemStatus::IdCollision,
      $this->itemFor($plan, 'taxonomy_term')->status,
    );
    unlink($package);
  }

  /**
   * Builds a package for a term, then puts a different term on its ID.
   *
   * Reproduces the real sequence: a term is authored on one site and
   * packaged, while the target independently allocates the same ID to
   * something unrelated.
   */
  private function packageTermThenReplaceItWithAnImposter(): string {
    $term = Term::create(['vid' => 'tags', 'name' => 'source term']);
    $term->save();
    $id = (int) $term->id();
    $package = $this->buildPackage((string) $term->uuid());

    $term->delete();
    $imposter = Term::create(['vid' => 'tags', 'tid' => $id, 'name' => 'unrelated local term']);
    $imposter->save();
    $this->assertSame($id, (int) $imposter->id(), 'The imposter must occupy the packaged ID.');
    $this->assertNotSame((string) $term->uuid(), (string) $imposter->uuid());

    return $package;
  }

  /**
   * Helper: builds a package containing one term.
   */
  private function buildPackage(string $uuid): string {
    $path = tempnam(sys_get_temp_dir(), 'cg-collision-') . '.zip';
    if (file_exists($path)) {
      unlink($path);
    }
    $this->container->get(ContentPackageBuilderInterface::class)->build(
      roots: [['entity_type' => 'taxonomy_term', 'uuid' => $uuid]],
      outputPath: $path,
    );
    return $path;
  }

  /**
   * Helper: returns the first plan item for an entity type.
   */
  private function itemFor(object $plan, string $entityType): object {
    foreach ($plan->items as $item) {
      if ($item->entityType === $entityType) {
        return $item;
      }
    }
    $this->fail(sprintf('No plan item for %s.', $entityType));
  }

}
