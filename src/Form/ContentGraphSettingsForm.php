<?php

declare(strict_types=1);

namespace Drupal\content_graph\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Chooses which entity types and bundles take part in the graph.
 *
 * Everything is graphed by default, which is the behaviour the module has
 * always had. This form exists to narrow that, because a site typically
 * has entity types whose rows are pure derived bookkeeping: path aliases
 * are regenerated from the content that owns them, content moderation
 * states are written on every moderated save, and neither is ever
 * something an editor promotes.
 *
 * Turning a type off has two effects worth understanding before using it:
 * the type stops being indexed, and it stops appearing in other entities'
 * dependency closures, so it is no longer carried inside their packages.
 * That is the intent for derived data and a mistake for authored content.
 *
 * Switching a type off stops it being indexed from that point on. Rows
 * already written stay, and so do the edges pointing at them, so a closure
 * can still walk into data that will never be refreshed again. Clearing
 * them needs `drush content-graph:rebuild --truncate`, because a plain
 * rebuild only clears the types it reindexes and therefore never touches an
 * excluded one. That is destructive, so it is not done from a settings
 * save.
 */
final class ContentGraphSettingsForm extends ConfigFormBase {

  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typedConfigManager,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityTypeBundleInfoInterface $bundleInfo,
    protected Connection $database,
  ) {
    parent::__construct($config_factory, $typedConfigManager);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('entity_type.manager'),
      $container->get('entity_type.bundle.info'),
      $container->get('database'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'content_graph_settings_form';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['content_graph.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('content_graph.settings');
    $disabledTypes = (array) ($config->get('disabled_entity_types') ?? []);
    $disabledBundles = (array) ($config->get('disabled_bundles') ?? []);

    $form['intro'] = [
      '#markup' => '<p>' . $this->t("Unchecked items are not indexed, and are not pulled into other content's dependency closures, so they are not carried inside packages either. Leave authored content checked; the useful thing to switch off is derived bookkeeping such as path aliases.") . '</p>',
    ];

    $form['types'] = [
      '#type' => 'container',
      '#tree' => TRUE,
    ];

    foreach ($this->graphableEntityTypes() as $entityTypeId => $label) {
      $typeEnabled = !in_array($entityTypeId, $disabledTypes, TRUE);
      $bundles = $this->bundleInfo->getBundleInfo($entityTypeId);

      $form['types'][$entityTypeId] = [
        '#type' => 'details',
        '#title' => $label,
        '#open' => FALSE,
        '#description' => $this->t('@count row(s) currently in the projection.', [
          '@count' => $this->indexedCount($entityTypeId),
        ]),
      ];
      $form['types'][$entityTypeId]['enabled'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Graph this entity type'),
        '#default_value' => $typeEnabled,
      ];

      // Only worth a bundle list when there is a real choice to make.
      if (count($bundles) > 1) {
        $options = [];
        foreach ($bundles as $bundleId => $info) {
          $options[$bundleId] = $info['label'] ?? $bundleId;
        }
        $excludedForType = (array) ($disabledBundles[$entityTypeId] ?? []);
        $form['types'][$entityTypeId]['bundles'] = [
          '#type' => 'checkboxes',
          '#title' => $this->t('Bundles'),
          '#options' => $options,
          '#default_value' => array_values(array_diff(array_keys($options), $excludedForType)),
          '#states' => [
            'visible' => [
              ':input[name="types[' . $entityTypeId . '][enabled]"]' => ['checked' => TRUE],
            ],
          ],
        ];
      }
    }

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $disabledTypes = [];
    $disabledBundles = [];

    foreach ((array) $form_state->getValue('types') as $entityTypeId => $values) {
      if (empty($values['enabled'])) {
        $disabledTypes[] = $entityTypeId;
        continue;
      }
      if (!isset($values['bundles']) || !is_array($values['bundles'])) {
        continue;
      }
      // Checked means graphed, so the excluded set is what was cleared.
      $checked = array_keys(array_filter($values['bundles']));
      $excluded = array_values(array_diff(array_keys($values['bundles']), $checked));
      if ($excluded !== []) {
        $disabledBundles[$entityTypeId] = $excluded;
      }
    }

    $this->config('content_graph.settings')
      ->set('disabled_entity_types', $disabledTypes)
      ->set('disabled_bundles', $disabledBundles)
      ->save();

    if ($disabledTypes !== [] || $disabledBundles !== []) {
      $this->messenger()->addWarning($this->t('This stops those items being indexed from now on. Rows already in the projection stay, and so do the edges pointing at them, so a dependency closure can still walk into data that will never be refreshed again. A plain <code>drush content-graph:rebuild</code> will not remove them either, because it only clears the types it reindexes. Use <code>drush content-graph:rebuild --truncate</code> to rebuild from empty.'));
    }

    parent::submitForm($form, $form_state);
  }

  /**
   * Entity types that could meaningfully be graphed.
   *
   * @return array<string, string>
   *   Labels keyed by entity type ID, sorted by label.
   */
  private function graphableEntityTypes(): array {
    $out = [];
    foreach ($this->entityTypeManager->getDefinitions() as $id => $definition) {
      if (!$definition->entityClassImplements(ContentEntityInterface::class)) {
        continue;
      }
      $out[$id] = $definition->getLabel() . ' (' . $id . ')';
    }
    asort($out);
    return $out;
  }

  /**
   * Counts projection rows for one entity type.
   *
   * Shown so the choice can be made against what is actually accumulating
   * rather than in the abstract.
   */
  private function indexedCount(string $entityTypeId): int {
    if (!$this->database->schema()->tableExists('content_graph_entity')) {
      return 0;
    }
    return (int) $this->database->select('content_graph_entity', 'e')
      ->condition('entity_type', $entityTypeId)
      ->countQuery()
      ->execute()
      ->fetchField();
  }

}
