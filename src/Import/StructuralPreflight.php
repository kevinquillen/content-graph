<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;

/**
 * Default structural preflight against the target site.
 *
 * Order matches the contract documented in
 * .plan/content-graph-promotion.md: modules first, bundles second, fields
 * last. Earlier failures still allow later checks to run so the operator
 * gets one complete report per dry run instead of fixing one error to
 * discover the next.
 *
 * The preflight intentionally does not enable modules, create bundles, or
 * register fields. content_graph owns content; CMI owns config. If the
 * target is missing structure, the remediation is `drush config:import`
 * (or equivalent), not a side effect of an import.
 */
final readonly class StructuralPreflight implements StructuralPreflightInterface {

  public function __construct(
    private ModuleHandlerInterface $moduleHandler,
    private EntityTypeBundleInfoInterface $bundleInfo,
    private EntityFieldManagerInterface $fieldManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function check(array $requires): array {
    $findings = [];

    foreach ($requires['modules'] ?? [] as $module) {
      if (!is_string($module) || $module === '') {
        continue;
      }
      if (!$this->moduleHandler->moduleExists($module)) {
        $findings[] = [
          'code' => 'missing_module',
          'message' => sprintf('Module "%s" is required by the package but is not enabled on the target.', $module),
          'name' => $module,
        ];
      }
    }

    foreach ($requires['bundles'] ?? [] as $bundle) {
      if (!is_array($bundle) || empty($bundle['entity_type']) || empty($bundle['bundle'])) {
        continue;
      }
      $info = $this->bundleInfo->getBundleInfo($bundle['entity_type']);
      if (!isset($info[$bundle['bundle']])) {
        $findings[] = [
          'code' => 'missing_bundle',
          'message' => sprintf(
            'Bundle "%s" of entity type "%s" is required but does not exist on the target.',
            $bundle['bundle'],
            $bundle['entity_type'],
          ),
          'entity_type' => $bundle['entity_type'],
          'bundle' => $bundle['bundle'],
        ];
      }
    }

    foreach ($requires['fields'] ?? [] as $field) {
      if (
        !is_array($field)
        || empty($field['entity_type'])
        || empty($field['bundle'])
        || empty($field['field'])
        || empty($field['type'])
      ) {
        continue;
      }
      $definitions = $this->fieldManager->getFieldDefinitions($field['entity_type'], $field['bundle']);
      if (!isset($definitions[$field['field']])) {
        $findings[] = [
          'code' => 'missing_field',
          'message' => $this->missingFieldMessage($field),
          'entity_type' => $field['entity_type'],
          'bundle' => $field['bundle'],
          'field' => $field['field'],
        ];
        continue;
      }
      $actualType = $definitions[$field['field']]->getType();
      if ($actualType !== $field['type']) {
        $findings[] = [
          'code' => 'field_type_mismatch',
          'message' => sprintf(
            'Field "%s" on %s.%s has type "%s" on the target but the package expects "%s".',
            $field['field'],
            $field['entity_type'],
            $field['bundle'],
            $actualType,
            $field['type'],
          ),
          'entity_type' => $field['entity_type'],
          'bundle' => $field['bundle'],
          'field' => $field['field'],
          'expected' => $field['type'],
          'actual' => $actualType,
        ];
      }
    }

    return [
      'passed' => $findings === [],
      'findings' => $findings,
    ];
  }

  /**
   * Explains a missing field, naming the real remedy where one is known.
   *
   * Trash's `deleted` field earns a special case because it is the
   * mismatch operators actually hit. Deletion promotes as trash state, so
   * a source with Trash enabled for an entity type packages a `deleted`
   * value; a target without it has nowhere to put that value and blocking
   * is the right outcome. But the generic message sends the operator
   * looking for a field to create, and the fix is a line of trash.settings
   * on the target — or Trash itself, if the site does not have it.
   *
   * Recognised by name and type together, and worded as a conditional,
   * because a site is free to have its own field called `deleted`. The two
   * cannot be told apart from here — the field is missing, so there is no
   * definition to ask who provides it — so the advice says "if this is
   * Trash's field" rather than asserting it.
   *
   * There is deliberately no matching check for a bundle that the target's
   * `trash.settings` omits. Trash adds `deleted` per entity type, so the
   * field is present for every bundle of an enabled type and an incoming
   * deletion lands and restores correctly whatever the bundle list says.
   * The list governs whether a *local* delete soft-deletes; blocking an
   * import on it would refuse a package that would have applied fine.
   *
   * @param array{entity_type: string, bundle: string, field: string, type: string} $field
   *   The required field the target does not have.
   */
  private function missingFieldMessage(array $field): string {
    $message = sprintf(
      'Field "%s" on %s.%s is required but does not exist on the target.',
      $field['field'],
      $field['entity_type'],
      $field['bundle'],
    );

    if ($field['field'] !== 'deleted' || $field['type'] !== 'timestamp') {
      return $message;
    }

    return $message . ' ' . ($this->moduleHandler->moduleExists('trash')
      ? sprintf(
        'If this is Trash\'s soft-deletion field, the source has Trash enabled for "%s" and this site does not, so it cannot record that content was deleted: add "%s" to trash.settings enabled_entity_types here.',
        $field['entity_type'],
        $field['entity_type'],
      )
      : sprintf(
        'If this is Trash\'s soft-deletion field, the source promotes deletions as trash state and this site does not have Trash installed, so it cannot record that content was deleted: install the trash module and enable it for "%s".',
        $field['entity_type'],
      ));
  }

}
