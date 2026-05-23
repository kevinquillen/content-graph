<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

use Drupal\Core\Entity\ContentEntityInterface;

/**
 * Serializes a content entity into a portable, content-addressed payload.
 *
 * Output is intended for inclusion in a promotion package. Reference fields
 * carry target UUIDs instead of local integer IDs so packages can move between
 * sites without ID collisions. The output is *not* a hashing input — that role
 * belongs to \Drupal\content_graph\GraphNormalizer, which deliberately omits
 * reference fields.
 */
interface ContentEntitySerializerInterface {

  /**
   * Serializes an entity for package inclusion.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity to serialize. Callers should pass the default revision;
   *   revision selection happens upstream.
   *
   * @return array{
   *   schema: string,
   *   entity_type: string,
   *   bundle: string,
   *   uuid: string,
   *   langcode: string,
   *   revision_id: string|null,
   *   revision_log: string|null,
   *   revision_uid_uuid: string|null,
   *   moderation_state: string|null,
   *   created: int|null,
   *   changed: int|null,
   *   fields: array<string, mixed>,
   *   translations: list<string>,
   *   warnings: list<string>,
   *   }
   *   Deterministic payload safe to JSON encode.
   */
  public function serialize(ContentEntityInterface $entity): array;

}
