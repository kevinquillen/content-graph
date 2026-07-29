<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Unit\Plugin\ContentGraphProvider;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\content_graph\Package\ContentEntitySerializerInterface;
use Drupal\content_graph\Plugin\ContentGraphProvider\DefaultEntityProvider;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for DefaultEntityProvider::supports().
 *
 * The catch-all provider rejects entities whose entity type declares
 * a UUID key in its annotation but overrides baseFieldDefinitions()
 * without calling parent — leaving the entity without an actual UUID
 * field. Drupal's content_graph_entity table has a unique key on
 * (entity_type, uuid) so empty-UUID rows would collide and crash the
 * bulk index.
 *
 * Surfacing example: votingapi's vote_result entity, which overrides
 * baseFieldDefinitions() without calling parent and therefore has no
 * uuid base field even though its annotation claims `uuid = "uuid"`.
 */
#[Group('content_graph')]
final class DefaultEntityProviderSupportsTest extends TestCase {

  /**
   * The default entity provider under test.
   */
  private DefaultEntityProvider $provider;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->provider = new DefaultEntityProvider(
      [],
      'default_entity',
      [],
      $this->createMock(EntityTypeManagerInterface::class),
      $this->createMock(ContentEntitySerializerInterface::class),
    );
  }

  /**
   * Rejects an entity that is not a content entity.
   */
  public function testRejectsNonContentEntity(): void {
    $entity = $this->createMock(EntityInterface::class);
    $this->assertFalse($this->provider->supports($entity));
  }

  /**
   * Accepts a content entity that exposes a UUID.
   */
  public function testAcceptsContentEntityWithUuid(): void {
    $entity = $this->createMock(ContentEntityInterface::class);
    $entity->method('uuid')->willReturn('0b6af32e-1234-…');
    $this->assertTrue($this->provider->supports($entity));
  }

  /**
   * Rejects a content entity whose uuid() returns NULL.
   *
   * Reproduces the votingapi vote_result case, a content entity whose
   * uuid() returns NULL because the inherited uuid base field was
   * dropped by an overriding baseFieldDefinitions().
   */
  public function testRejectsContentEntityWithNullUuid(): void {
    $entity = $this->createMock(ContentEntityInterface::class);
    $entity->method('uuid')->willReturn(NULL);
    $this->assertFalse(
      $this->provider->supports($entity),
      'Vote_result-style entity (NULL uuid) must not be claimed.',
    );
  }

  /**
   * Rejects a content entity whose uuid() returns an empty string.
   *
   * Belt-and-suspenders coverage: some custom storage implementations
   * return '' instead of NULL for missing keys.
   */
  public function testRejectsContentEntityWithEmptyStringUuid(): void {
    $entity = $this->createMock(ContentEntityInterface::class);
    $entity->method('uuid')->willReturn('');
    $this->assertFalse($this->provider->supports($entity));
  }

}
