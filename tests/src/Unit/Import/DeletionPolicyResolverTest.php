<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Unit\Import;

use Drupal\content_graph\Import\DeletionPolicy;
use Drupal\content_graph\Import\DeletionPolicyResolver;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests how a target resolves what a tombstone means.
 *
 * Unit rather than kernel: this is configuration reasoning with no
 * entities involved, so it costs 7ms instead of 3s.
 *
 * The property worth pinning is that nothing here can turn destructive by
 * accident. Deletion is gated three times, and two of those gates live in
 * this class: a policy has to say `delete`, and the entity type has to be
 * separately allowlisted. Either alone does nothing irreversible.
 */
#[Group('content_graph')]
final class DeletionPolicyResolverTest extends TestCase {

  /**
   * A target with no configuration does nothing.
   *
   * The default matters more than the rest: a site that has never heard
   * of this feature must be unaffected by a package carrying deletions.
   */
  public function testUnconfiguredTargetIgnoresTombstones(): void {
    $resolver = $this->resolver([]);

    $this->assertSame(DeletionPolicy::Ignore, $resolver->forEntityType('node'));
    $this->assertFalse($resolver->hardDeleteAllowed('node'));
  }

  /**
   * A per-type policy overrides the default.
   */
  public function testPerTypePolicyOverridesTheDefault(): void {
    $resolver = $this->resolver([
      'default_policy' => 'ignore',
      'policies' => ['node' => 'unpublish'],
    ]);

    $this->assertSame(DeletionPolicy::Unpublish, $resolver->forEntityType('node'));
    $this->assertSame(DeletionPolicy::Ignore, $resolver->forEntityType('media'));
  }

  /**
   * Asking for delete without the allowlist downgrades to unpublish.
   *
   * The operator's intent was to remove the content from view. The safe
   * half of that is honoured; the irreversible half is not.
   */
  public function testDeleteWithoutAllowlistDowngradesToUnpublish(): void {
    $resolver = $this->resolver([
      'policies' => ['node' => 'delete'],
      'allow_hard_delete' => [],
    ]);

    $this->assertSame(DeletionPolicy::Unpublish, $resolver->forEntityType('node'));
  }

  /**
   * Both gates open means hard delete.
   */
  public function testDeleteIsHonouredWhenTheTypeIsAllowlisted(): void {
    $resolver = $this->resolver([
      'policies' => ['node' => 'delete'],
      'allow_hard_delete' => ['node'],
    ]);

    $this->assertSame(DeletionPolicy::Delete, $resolver->forEntityType('node'));
  }

  /**
   * Allowlisting alone does not delete anything.
   *
   * The paired case to the one above: without it, the two gates could
   * collapse into one and the test above would not notice.
   */
  public function testAllowlistAloneDoesNotDelete(): void {
    $resolver = $this->resolver(['allow_hard_delete' => ['node']]);

    $this->assertSame(DeletionPolicy::Ignore, $resolver->forEntityType('node'));
  }

  /**
   * A misconfigured policy name falls back to doing nothing.
   *
   * A typo must leave a target inert rather than break every import or,
   * worse, fall through to something destructive.
   */
  public function testUnknownPolicyNameFallsBackToIgnore(): void {
    $resolver = $this->resolver(['policies' => ['node' => 'destroy-everything']]);

    $this->assertSame(DeletionPolicy::Ignore, $resolver->forEntityType('node'));
  }

  /**
   * The allowlist is read whether config gives a list or a keyed map.
   *
   * Config sequences and checkbox-derived arrays serialise differently,
   * and a settings form that produced the second shape would otherwise
   * silently fail open.
   */
  public function testAllowlistAcceptsBothConfigShapes(): void {
    $this->assertTrue($this->resolver(['allow_hard_delete' => ['node']])->hardDeleteAllowed('node'));
    $this->assertTrue($this->resolver(['allow_hard_delete' => ['node' => 'node']])->hardDeleteAllowed('node'));
  }

  /**
   * Helper: a resolver reading the given configuration values.
   */
  private function resolver(array $values): DeletionPolicyResolver {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(
      static fn (string $key): mixed => $values[$key] ?? NULL,
    );
    $factory = $this->createMock(ConfigFactoryInterface::class);
    $factory->method('get')->willReturn($config);
    return new DeletionPolicyResolver($factory);
  }

}
