<?php

declare(strict_types=1);

namespace Drupal\content_graph\Form;

use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Admin form for building promotion packages without Drush.
 *
 * One job: choose some content by name and package it, plus everything
 * it references.
 *
 * It used to offer three selection modes, adding "all entities of these
 * types" and "every indexed entity". Both are gone. They read as peers
 * of picking a few items while differing by four orders of magnitude
 * (65k entities on a mid-sized site), and every mode ran through the
 * same synchronous form POST, so the two large ones were guaranteed to
 * exhaust the execution limit. An option that cannot complete is worse
 * than an absent one. `drush cgxp --all` and `--entity-types` still do
 * it, with `--chunk-size` for splitting, which is where an export that
 * size belongs.
 *
 * Preview shows the manifest counts, requires block, and warnings
 * without writing a zip. Build & download streams the package as a
 * BinaryFileResponse and deletes the temp file after the response
 * sends.
 *
 * For packaging content already listed in a view, the bulk action in
 * content_graph_staging is the better route: it assembles under batch.
 */
final class ContentGraphPromoteForm extends FormBase {

  /**
   * DOM id of the container holding the autocomplete rows.
   */
  private const ROWS_WRAPPER_ID = 'content-graph-entity-rows';

  /**
   * Form storage key for how many rows to render.
   */
  private const ROW_COUNT_KEY = 'content_graph_row_count';

  /**
   * Form storage key for the entity type the rows belong to.
   */
  private const ROW_TYPE_KEY = 'content_graph_row_type';

  public function __construct(
    protected ContentPackageBuilderInterface $packageBuilder,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityTypeBundleInfoInterface $bundleInfo,
    protected FileSystemInterface $fileSystem,
    protected AccountInterface $currentUser,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(ContentPackageBuilderInterface::class),
      $container->get('entity_type.manager'),
      $container->get('entity_type.bundle.info'),
      $container->get('file_system'),
      $container->get('current_user'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'content_graph_promote_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $options = $this->graphedEntityTypeOptions();

    if ($options === []) {
      $form['none'] = [
        '#markup' => '<p>' . $this->t('No entity types are available to package. Every type is either excluded from the graph or cannot be searched by name.') . '</p>',
      ];

      return $form;
    }

    $form['picker'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Choose content'),
      '#tree' => TRUE,
    ];

    // One row per root, each carrying its own type. Scoping the type to
    // the row rather than the form lets one package mix nodes, media and
    // terms, and means changing one row cannot invalidate the IDs
    // already chosen in another.
    $rowCount = $this->rowCountValue($form_state);

    $form['picker']['entities'] = [
      '#type' => 'container',
      '#attributes' => ['id' => self::ROWS_WRAPPER_ID],
      '#tree' => TRUE,
    ];

    for ($delta = 0; $delta < $rowCount; $delta++) {
      $rowType = $this->rowType($form_state, $delta, $options);
      $rowId = self::ROWS_WRAPPER_ID . '-' . $delta;

      $form['picker']['entities'][$delta] = [
        '#type' => 'container',
        '#attributes' => ['id' => $rowId],
      ];
      $form['picker']['entities'][$delta]['entity_type'] = [
        '#type' => 'select',
        '#title' => $this->t('Type'),
        '#title_display' => $delta === 0 ? 'before' : 'invisible',
        '#options' => $options,
        '#default_value' => $rowType,
        // entity_autocomplete fixes #target_type at build time, so the
        // row has to be rebuilt for the change to reach it.
        '#ajax' => [
          'callback' => '::refreshRow',
          'wrapper' => $rowId,
        ],
      ];
      $form['picker']['entities'][$delta]['entity'] = [
        '#type' => 'entity_autocomplete',
        '#target_type' => $rowType,
        '#title' => $this->t('Content'),
        '#title_display' => $delta === 0 ? 'before' : 'invisible',
      ];
    }

    $form['picker']['add_more'] = [
      '#type' => 'submit',
      '#value' => $this->t('Add another item'),
      '#submit' => ['::submitAddRow'],
      // Only the picker: adding a row must not demand the rest of the
      // form be valid first.
      '#limit_validation_errors' => [['picker']],
      '#ajax' => [
        'callback' => '::refreshRows',
        'wrapper' => self::ROWS_WRAPPER_ID,
      ],
    ];

    $form['include_private'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Include private:// file bytes'),
      '#description' => $this->t('Off by default. Turn on only when promoting to a target that needs access-controlled assets.'),
    ];

    $form['actions']['#type'] = 'actions';
    $form['actions']['preview'] = [
      '#type' => 'submit',
      '#value' => $this->t('Preview plan'),
      '#submit' => ['::submitPreview'],
    ];
    $form['actions']['build'] = [
      '#type' => 'submit',
      '#value' => $this->t('Build & download package'),
      '#submit' => ['::submitBuild'],
    ];

    if ($preview = $form_state->get('preview')) {
      $form['preview'] = $this->renderPreview($preview);
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // Routed to one of the specific submit handlers; this satisfies
    // FormBase's abstract method without executing in normal flow.
  }

  /**
   * Preview action: runs the planner and renders manifest + counts.
   */
  public function submitPreview(array &$form, FormStateInterface $form_state): void {
    try {
      $roots = $this->resolveSelection($form_state);
    }
    catch (\InvalidArgumentException $e) {
      $this->messenger()->addError($e->getMessage());
      $form_state->setRebuild(TRUE);
      return;
    }

    $preview = $this->packageBuilder->preview(
      roots: $roots,
      operatorUuid: $this->operatorUuid(),
      options: ['include_private' => (bool) $form_state->getValue('include_private')],
    );

    $form_state->set('preview', $preview);
    $form_state->setRebuild(TRUE);
  }

  /**
   * Build action: writes a temp zip and streams it as a download.
   *
   * The response is handed to the form state rather than returned.
   * FormSubmitter::doSubmitForm() discards whatever a #submit callback
   * returns and reads the response off the form state instead, so
   * returning it here built the package, dropped the response on the
   * floor, and let the form fall through to its default redirect. The
   * page appeared to reload with nothing to show for it.
   */
  public function submitBuild(array &$form, FormStateInterface $form_state): void {
    try {
      $roots = $this->resolveSelection($form_state);
    }
    catch (\InvalidArgumentException $e) {
      $this->messenger()->addError($e->getMessage());
      $form_state->setRebuild(TRUE);
      return;
    }

    $tempPath = $this->fileSystem->tempnam('temporary://', 'cg-package-');
    $tempReal = $tempPath === FALSE ? FALSE : $this->fileSystem->realpath($tempPath);
    if ($tempReal === FALSE) {
      $this->messenger()->addError($this->t('Failed to allocate temp file for the package.'));
      $form_state->setRebuild(TRUE);
      return;
    }

    $report = $this->packageBuilder->build(
      roots: $roots,
      outputPath: $tempReal,
      operatorUuid: $this->operatorUuid(),
      options: ['include_private' => (bool) $form_state->getValue('include_private')],
    );

    $filename = sprintf('content-graph-%s.zip', substr($report['package_uuid'], 0, 8));
    $response = new BinaryFileResponse($tempReal);
    $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename);
    $response->headers->set('Content-Type', 'application/zip');
    $response->deleteFileAfterSend(TRUE);
    $form_state->setResponse($response);
  }

  /**
   * AJAX callback: re-renders the row whose type just changed.
   */
  public function refreshRow(array &$form, FormStateInterface $form_state): array {
    $trigger = $form_state->getTriggeringElement();
    // Drop the 'entity_type' leaf to land on the row container.
    $parents = array_slice($trigger['#array_parents'], 0, -1);

    return NestedArray::getValue($form, $parents);
  }

  /**
   * AJAX callback: re-renders the whole stack after a row is added.
   */
  public function refreshRows(array &$form, FormStateInterface $form_state): array {
    return $form['picker']['entities'];
  }

  /**
   * Appends one empty row.
   */
  public function submitAddRow(array &$form, FormStateInterface $form_state): void {
    $form_state->set(self::ROW_COUNT_KEY, $this->rowCountValue($form_state) + 1);
    $form_state->setRebuild(TRUE);
  }

  /**
   * The entity type one row is bound to.
   *
   * Recorded per row so a change can be detected: the autocomplete
   * beside it still holds an ID belonging to the previous type, and
   * leaving that in place submits an ID the new type's handler cannot
   * resolve.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param int $delta
   *   The row index.
   * @param array<string, string> $options
   *   The available entity type options.
   */
  private function rowType(FormStateInterface $form_state, int $delta, array $options): string {
    $chosen = (string) ($form_state->getValue(['picker', 'entities', $delta, 'entity_type']) ?? '');
    $type = $chosen !== '' && isset($options[$chosen])
      ? $chosen
      : (isset($options['node']) ? 'node' : (string) array_key_first($options));

    $known = $form_state->get(self::ROW_TYPE_KEY) ?? [];

    if (($known[$delta] ?? NULL) !== NULL && $known[$delta] !== $type) {
      $input = $form_state->getUserInput();
      unset($input['picker']['entities'][$delta]['entity']);
      $form_state->setUserInput($input);
    }

    $known[$delta] = $type;
    $form_state->set(self::ROW_TYPE_KEY, $known);

    return $type;
  }

  /**
   * The stored row count, never below one.
   */
  private function rowCountValue(FormStateInterface $form_state): int {
    $count = $form_state->get(self::ROW_COUNT_KEY);

    return is_int($count) && $count > 0 ? $count : 1;
  }

  /**
   * Resolves the chosen content into package roots.
   *
   * The packager works in uuids while the autocomplete yields local
   * IDs, so they are loaded to translate.
   *
   * @return list<array{entity_type: string, uuid: string}>
   *   The chosen root descriptors.
   */
  private function resolveSelection(FormStateInterface $form_state): array {
    $rows = $form_state->getValue(['picker', 'entities']);
    $idsByType = [];

    foreach (is_array($rows) ? $rows : [] as $row) {
      if (!is_array($row)) {
        continue;
      }

      $entityType = (string) ($row['entity_type'] ?? '');
      $id = $row['entity'] ?? NULL;
      $id = is_array($id) ? ($id['target_id'] ?? NULL) : $id;

      // An empty row is how an operator leaves a spare on the form, so
      // it is skipped rather than treated as a mistake.
      if ($entityType === '' || $id === NULL || $id === '') {
        continue;
      }

      $idsByType[$entityType][] = $id;
    }

    if ($idsByType === []) {
      throw new \InvalidArgumentException('Choose at least one piece of content.');
    }

    $roots = [];

    foreach ($idsByType as $entityType => $ids) {
      if (!$this->entityTypeManager->hasDefinition($entityType)) {
        continue;
      }

      foreach ($this->entityTypeManager->getStorage($entityType)->loadMultiple($ids) as $entity) {
        $uuid = (string) $entity->uuid();

        if ($uuid !== '') {
          $roots[] = ['entity_type' => $entityType, 'uuid' => $uuid];
        }
      }
    }

    if ($roots === []) {
      throw new \InvalidArgumentException('None of the chosen content could be loaded.');
    }

    return $roots;
  }

  /**
   * Entity types that are both graphed and searchable by name.
   *
   * Three filters, each for a different reason. Content entities only,
   * because config ships via drush cim. A label key, because without one
   * the autocomplete has nothing to match against and would never return
   * a result. And not excluded from the graph: an excluded type is not
   * indexed, so it has no projection row and cannot be a package root.
   *
   * Scope is read as exclusions because that is how it is stored, with
   * an empty list meaning everything participates.
   *
   * @return array<string, string>
   *   Option labels keyed by entity type ID.
   */
  private function graphedEntityTypeOptions(): array {
    $disabled = $this->config('content_graph.settings')->get('disabled_entity_types');
    $disabled = is_array($disabled) ? array_flip($disabled) : [];

    $out = [];

    foreach ($this->entityTypeManager->getDefinitions() as $id => $definition) {
      if (!$definition->entityClassImplements(ContentEntityInterface::class)) {
        continue;
      }

      if (!$definition->hasKey('label') || !$definition->hasKey('uuid')) {
        continue;
      }

      if (isset($disabled[$id])) {
        continue;
      }

      $out[$id] = $definition->getLabel() . ' (' . $id . ')';
    }

    asort($out);

    return $out;
  }

  /**
   * Renders the preview render array.
   */
  private function renderPreview(array $preview): array {
    $manifest = $preview['manifest'] ?? [];
    $report = $preview['report'] ?? [];
    $counts = $report['counts'] ?? [];

    $rows = [];
    foreach (['entities', 'edges', 'assets'] as $key) {
      $rows[] = [ucfirst($key), (string) ($counts[$key] ?? 0)];
    }
    $build = [
      '#type' => 'details',
      '#title' => $this->t('Plan preview'),
      '#open' => TRUE,
    ];
    $build['counts'] = [
      '#type' => 'table',
      '#header' => [$this->t('What'), $this->t('Count')],
      '#rows' => $rows,
    ];

    if (!empty($manifest['requires']['modules'])) {
      $build['requires_modules'] = [
        '#markup' => '<p><strong>' . $this->t('Required modules on target:') . '</strong> '
        . htmlspecialchars(implode(', ', $manifest['requires']['modules']), ENT_QUOTES, 'UTF-8')
        . '</p>',
      ];
    }
    if (!empty($report['warnings'])) {
      $build['warnings'] = [
        '#theme' => 'item_list',
        '#title' => $this->t('Warnings'),
        '#items' => array_map(static fn ($w) => htmlspecialchars((string) $w, ENT_QUOTES, 'UTF-8'), $report['warnings']),
      ];
    }
    return $build;
  }

  /**
   * Returns the current user's UUID for manifest attribution.
   */
  private function operatorUuid(): ?string {
    $account = $this->entityTypeManager->getStorage('user')->load($this->currentUser->id());
    return $account instanceof EntityInterface ? (string) $account->uuid() : NULL;
  }

}
