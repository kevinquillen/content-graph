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
 * the identity fields needed to attribute authorship survive (uuid and
 * name). Account material — pass, init, roles, last login/access
 * timestamps, and status — is omitted so a package
 * cannot exfiltrate credentials or quietly grant privileges on the
 * target. The importer is responsible for landing stubs blocked until an
 * administrator activates them.
 *
 * The email address is omitted too. Packages are built for operators who
 * usually may not see other accounts' email, and PackageAccessChecker
 * exempts these stubs on the basis that they carry nothing such an
 * operator could not already see. Users are matched by UUID, which the
 * environments share as clones, so nothing on the import side needs it;
 * an existing target account keeps its own address, because a field
 * absent from the payload is left alone.
 *
 * The personal settings (preferred_langcode, preferred_admin_langcode and
 * timezone) are omitted for the same reason: core lets only the account
 * owner or a user administrator view them. A newly created stub takes
 * the target's defaults, and an existing account keeps its own.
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
   * Everything not on this list is stripped from the `fields` map before
   * the payload is written to the package. Add only fields that anyone who
   * may view the account may also view: see the class docblock.
   */
  private const PACKAGED_USER_FIELDS = [
    'uuid',
    'name',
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

  /**
   * {@inheritdoc}
   *
   * Hash only the fields that user packages actually ship — anything
   * else mutating wouldn't affect the package contents and shouldn't
   * affect the projection's content_hash either. Without this filter
   * every user login flips the hash (Drupal updates `access` and
   * `login` on each authenticated request), which makes the import
   * planner spuriously classify the user as `create_revision` even
   * though the meaningful payload (the name) hasn't
   * changed.
   *
   * Note: `uuid` is part of PACKAGED_USER_FIELDS but lives at the
   * top of the normalized payload (alongside entity_type, label),
   * not inside the `fields` block. It contributes to the hash via
   * that top-level key regardless of this list.
   */
  public function hashableFields(EntityInterface $entity): ?array {
    return ['name'];
  }

}
