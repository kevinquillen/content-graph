<?php

declare(strict_types=1);

namespace Drupal\content_graph\Plugin\ContentGraphProvider;

use Drupal\content_graph\Attribute\ContentGraphProvider;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Provides user graph support.
 *
 * Users appear in promotion packages as stripped stubs by default: only
 * the identity fields needed to attribute authorship survive (uuid, name,
 * mail, preferred_langcode, timezone). Account material — pass, init,
 * roles, last login/access timestamps, and status — is omitted so a
 * package cannot exfiltrate credentials or quietly grant privileges on
 * the target. The importer is responsible for landing stubs blocked
 * until an administrator activates them.
 *
 * Ships in the main module because user references appear on every
 * content entity (uid, revision_uid) and the scrubbing must always
 * apply — a disabled provider would let unredacted user payloads
 * cross the wire.
 */
#[ContentGraphProvider(
  id: 'user',
  label: new TranslatableMarkup('User provider'),
  priority: 20,
)]
final class UserProvider extends DefaultEntityProvider {

  /**
   * Identity fields kept on the packaged user payload.
   *
   * `mail` stays so the importer can match by email when UUID lookup
   * fails. Everything else not on this list is stripped from the
   * `fields` map before the payload is written to the package.
   */
  private const PACKAGED_USER_FIELDS = [
    'uuid',
    'name',
    'mail',
    'preferred_langcode',
    'preferred_admin_langcode',
    'timezone',
  ];

  /**
   * {@inheritdoc}
   */
  public function supports(EntityInterface $entity): bool {
    return $entity->getEntityTypeId() === 'user';
  }

  /**
   * {@inheritdoc}
   */
  public function serializeForPackage(EntityInterface $entity): array {
    $payload = parent::serializeForPackage($entity);
    if ($payload === []) {
      return $payload;
    }
    $kept = array_flip(self::PACKAGED_USER_FIELDS);
    $payload['fields'] = array_intersect_key($payload['fields'], $kept);
    $payload['user_stub'] = TRUE;
    return $payload;
  }

}
