<?php

declare(strict_types=1);

namespace Drupal\content_graph\Access;

use Drupal\content_graph\GraphTraversalInterface;
use Drupal\content_graph\SensitiveFieldRedactor;
use Drupal\content_graph\TrashAwareLoader;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\file\FileInterface;

/**
 * Decides whether an account may package a closure, before it is built.
 *
 * The package builder walks the whole dependency closure and serializes
 * every stored field, because it also serves system work such as Drush
 * exports, where there is no user to ask. Checking only the roots, as the
 * dispatcher did, let a sender push anything a viewable root referenced
 * and any field on it, regardless of their own access, to a destination.
 *
 * This fails closed. Dropping what the sender cannot see would change
 * what a package means on the target, so instead the whole package is
 * refused, with one line per thing that blocked it: each field the sender
 * cannot read, and each reference, named by the visible entity and field
 * it comes from, that leads to content they cannot view. Hidden content
 * itself is never named.
 *
 * Checked per translation, since a package carries every translation and
 * access can differ by language. Entity access goes through
 * GraphAccessWrapper, so inline blocks take their parent's access as they
 * do in the previews, and its bypass permission applies here as well.
 *
 * User entities are exempt. They are packaged as fixed attribution stubs
 * (UserProvider): a uuid and a name, never the email address or the
 * personal settings, which core restricts. Core also denies view access to
 * other accounts to most roles, so checking stubs would refuse nearly
 * every send while protecting nothing the stub carries. The exemption
 * rests on the stub staying that small.
 *
 * Private file bytes, when the package will carry them, must also pass
 * hook_file_download() as they would for a download. Entity access on the
 * file covers core's own rule, but any module may refuse a private file
 * there, and the package would otherwise hand over bytes the site would
 * not serve.
 */
final readonly class PackageAccessChecker {

  /**
   * Entity types packaged as stubs rather than as content.
   */
  private const STUB_ENTITY_TYPES = ['user'];

  public function __construct(
    private GraphTraversalInterface $traversal,
    private TrashAwareLoader $loader,
    private GraphAccessWrapper $access,
    private SensitiveFieldRedactor $redactor,
    private EntityTypeManagerInterface $entityTypeManager,
    private StreamWrapperManagerInterface $streamWrapperManager,
    private ModuleHandlerInterface $moduleHandler,
    private AccountSwitcherInterface $accountSwitcher,
  ) {
  }

  /**
   * Refuses the package when any of it is hidden from the account.
   *
   * @param list<array{entity_type: string, uuid: string}> $roots
   *   The roots the package will be built from.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account the package is being built for.
   * @param bool $includePrivateFiles
   *   Whether the package will carry private:// file bytes.
   *
   * @throws \Drupal\content_graph\Access\PackageAccessDeniedException
   *   Listing everything that blocked it.
   */
  public function assertCanPackage(array $roots, AccountInterface $account, bool $includePrivateFiles = FALSE): void {
    $problems = $this->problems($roots, $account, $includePrivateFiles);
    if ($problems !== []) {
      throw new PackageAccessDeniedException($problems);
    }
  }

  /**
   * Lists what would stop the account packaging these roots.
   *
   * @param list<array{entity_type: string, uuid: string}> $roots
   *   The roots the package will be built from.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account the package is being built for.
   * @param bool $includePrivateFiles
   *   Whether the package will carry private:// file bytes.
   *
   * @return list<string>
   *   One readable line per problem, or an empty list when it may proceed.
   */
  public function problems(array $roots, AccountInterface $account, bool $includePrivateFiles = FALSE): array {
    if ($this->access->hasBypass($account)) {
      return [];
    }

    $closure = $this->traversal->dependencyClosure($roots);
    $entities = $this->load($closure['entities'] ?? []);

    $hidden = [];
    $privateFiles = [];
    $problems = [];
    foreach ($entities as $key => $entity) {
      if (in_array($entity->getEntityTypeId(), self::STUB_ENTITY_TYPES, TRUE)) {
        continue;
      }

      if (!$this->canViewEveryTranslation($entity, $account)) {
        $hidden[$key] = TRUE;
        continue;
      }

      foreach ($this->unreadableFields($entity, $account) as $fieldName) {
        $problems[] = sprintf('%s cannot be sent: you cannot view its %s field.', $this->describe($entity), $fieldName);
      }

      if ($includePrivateFiles && $entity instanceof FileInterface && $this->streamWrapperManager->getScheme($entity->getFileUri()) === 'private') {
        $privateFiles[$key] = $entity->getFileUri();
      }
    }

    return array_merge(
      $this->hiddenReferenceProblems($closure['edges'] ?? [], $entities, $hidden),
      $problems,
      $this->undownloadableFileProblems($closure['edges'] ?? [], $entities, $hidden, $privateFiles, $account),
    );
  }

  /**
   * Describes each reference to a private file the account may not download.
   *
   * Runs hook_file_download() as the account, the way a download request
   * would, and refuses the file when any implementation returns -1 or none
   * claims it. The account is switched because implementations read the
   * current user rather than taking one. Lines name the visible entity and
   * field holding the file, never the file.
   *
   * @param list<array> $edges
   *   The closure's edges.
   * @param array<string, \Drupal\Core\Entity\EntityInterface> $entities
   *   The loaded closure, keyed by "entity_type:uuid".
   * @param array<string, true> $hidden
   *   Keys of the entities the account cannot view.
   * @param array<string, string> $privateFiles
   *   URIs of the viewable private files, keyed like $entities.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account the package is being built for.
   *
   * @return list<string>
   *   One line per referring entity and field.
   */
  private function undownloadableFileProblems(array $edges, array $entities, array $hidden, array $privateFiles, AccountInterface $account): array {
    if ($privateFiles === []) {
      return [];
    }

    $denied = [];
    $this->accountSwitcher->switchTo($account);
    try {
      foreach ($privateFiles as $key => $uri) {
        $headers = $this->moduleHandler->invokeAll('file_download', [$uri]);
        if ($headers === [] || in_array(-1, $headers, TRUE)) {
          $denied[$key] = TRUE;
        }
      }
    }
    finally {
      $this->accountSwitcher->switchBack();
    }

    if ($denied === []) {
      return [];
    }

    $problems = [];
    foreach ($edges as $edge) {
      $target = $edge['target_entity_type'] . ':' . $edge['target_uuid'];
      $source = $edge['source_entity_type'] . ':' . $edge['source_uuid'];
      if (!isset($denied[$target]) || isset($hidden[$source]) || !isset($entities[$source])) {
        continue;
      }

      $problems[$source . '|' . $edge['field_name']] = sprintf(
        '%s cannot be sent with private files: its %s field holds a file you cannot download.',
        $this->describe($entities[$source]),
        $edge['field_name'],
      );
    }

    if ($problems === []) {
      $problems[] = 'The selection includes a private file you cannot download.';
    }

    return array_values($problems);
  }

  /**
   * Loads the closure's entities, keyed by "entity_type:uuid".
   *
   * Trash-aware, since a trashed entity is still packaged.
   *
   * @return array<string, \Drupal\Core\Entity\EntityInterface>
   *   The loaded entities. Rows with no entity behind them are omitted;
   *   the builder reports those as missing on its own.
   */
  private function load(array $rows): array {
    $uuids = [];
    foreach ($rows as $row) {
      $type = (string) ($row['entity_type'] ?? '');
      if ($type !== '' && $this->entityTypeManager->hasDefinition($type)) {
        $uuids[$type][] = (string) ($row['uuid'] ?? '');
      }
    }

    $entities = [];
    foreach ($uuids as $type => $list) {
      foreach ($this->loader->loadByUuids($type, array_values(array_unique($list))) as $uuid => $entity) {
        $entities[$type . ':' . $uuid] = $entity;
      }
    }

    return $entities;
  }

  /**
   * Returns whether the account may view every translation of the entity.
   */
  private function canViewEveryTranslation(EntityInterface $entity, AccountInterface $account): bool {
    foreach ($this->translations($entity) as $translation) {
      if (!$this->access->canViewEntity($translation, $account)) {
        return FALSE;
      }
    }

    return TRUE;
  }

  /**
   * Returns the names of stored, non-empty fields the account cannot view.
   *
   * Only fields that would be serialized are checked: computed fields are
   * not stored, empty ones are omitted from the payload, and denylisted
   * ones are redacted whoever sends them. A field shared across
   * translations is checked once.
   *
   * @return list<string>
   *   The unreadable field names.
   */
  private function unreadableFields(EntityInterface $entity, AccountInterface $account): array {
    if (!$entity instanceof ContentEntityInterface) {
      return [];
    }

    $unreadable = [];
    foreach ($this->translations($entity) as $translation) {
      foreach ($translation->getFieldDefinitions() as $fieldName => $definition) {
        if (isset($unreadable[$fieldName]) || $definition->isComputed() || $this->redactor->isRedacted($fieldName)) {
          continue;
        }
        if (!$translation->isDefaultTranslation() && !$definition->isTranslatable()) {
          continue;
        }
        if ($translation->get($fieldName)->isEmpty()) {
          continue;
        }
        if (!$this->access->canViewField($translation, $fieldName, $account)) {
          $unreadable[$fieldName] = $fieldName;
        }
      }
    }

    return array_values($unreadable);
  }

  /**
   * Describes each reference from visible content to hidden content.
   *
   * Named by the visible entity and the field, never by the target, so
   * the sender learns where the problem is without learning what it is.
   * Hidden content reachable only through other hidden content is covered
   * by the line for the first hidden entity on its path.
   *
   * @param list<array> $edges
   *   The closure's edges.
   * @param array<string, \Drupal\Core\Entity\EntityInterface> $entities
   *   The loaded closure, keyed by "entity_type:uuid".
   * @param array<string, true> $hidden
   *   Keys of the entities the account cannot view.
   *
   * @return list<string>
   *   One line per referring entity and field.
   */
  private function hiddenReferenceProblems(array $edges, array $entities, array $hidden): array {
    if ($hidden === []) {
      return [];
    }

    $problems = [];
    foreach ($edges as $edge) {
      $target = $edge['target_entity_type'] . ':' . $edge['target_uuid'];
      $source = $edge['source_entity_type'] . ':' . $edge['source_uuid'];
      if (!isset($hidden[$target]) || isset($hidden[$source]) || !isset($entities[$source])) {
        continue;
      }

      $problems[$source . '|' . $edge['field_name']] = sprintf(
        '%s cannot be sent: its %s field references content you cannot view.',
        $this->describe($entities[$source]),
        $edge['field_name'],
      );
    }

    // Every hidden entity reachable from a visible one is covered above, so
    // this only fires when a root itself is hidden.
    if ($problems === []) {
      $problems[] = 'The selection includes content you cannot view.';
    }

    return array_values($problems);
  }

  /**
   * Returns the entity and each of its translations.
   *
   * @return list<\Drupal\Core\Entity\EntityInterface>
   *   The default translation first.
   */
  private function translations(EntityInterface $entity): array {
    if (!$entity instanceof ContentEntityInterface) {
      return [$entity];
    }

    $translations = [];
    foreach (array_keys($entity->getTranslationLanguages()) as $langcode) {
      $translations[] = $entity->getTranslation($langcode);
    }

    return $translations;
  }

  /**
   * Names an entity the account can see, for a problem line.
   */
  private function describe(EntityInterface $entity): string {
    return sprintf(
      '%s "%s" (%s)',
      $entity->getEntityType()->getLabel(),
      $entity->label() ?? $entity->uuid(),
      $entity->uuid(),
    );
  }

}
