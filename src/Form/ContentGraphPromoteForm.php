<?php

declare(strict_types=1);

namespace Drupal\content_graph\Form;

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
    $form['picker'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Choose content'),
      '#attributes' => ['id' => 'content-graph-picker'],
      '#tree' => TRUE,
    ];
    $form['picker']['entity_type'] = [
      '#type' => 'select',
      '#title' => $this->t('Type'),
      '#options' => $this->autocompletableEntityTypeOptions(),
      '#default_value' => $this->selectedPickerType($form_state),
      // Changing the type has to rebuild the autocomplete beside it,
      // since #target_type is fixed at build time.
      '#ajax' => [
        'callback' => '::refreshPickerControls',
        'wrapper' => 'content-graph-picker',
      ],
    ];
    // entity_autocomplete binds to one target type, so the select above
    // drives it. Rebuilt on every AJAX round trip so #target_type
    // follows whatever the operator picked.
    $selectedType = $this->selectedPickerType($form_state);
    // One autocomplete per row with an Add button, the multi-value
    // widget editors already know. The row count lives in form storage
    // because it has to survive the AJAX rebuild that grows it.
    $rowCount = $this->rowCount($form_state, $selectedType);

    $form['picker']['entities'] = [
      '#type' => 'container',
      '#attributes' => ['id' => self::ROWS_WRAPPER_ID],
      '#tree' => TRUE,
    ];

    for ($delta = 0; $delta < $rowCount; $delta++) {
      $form['picker']['entities'][$delta] = [
        '#type' => 'entity_autocomplete',
        '#target_type' => $selectedType,
        '#title' => $this->t('Content'),
        // One visible label above the stack rather than one per row.
        '#title_display' => $delta === 0 ? 'before' : 'invisible',
        '#description' => $delta === $rowCount - 1
          ? $this->t('Start typing a title, then pick from the list.')
          : NULL,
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
   * AJAX callback: re-renders the picker after a type change.
   */
  public function refreshPickerControls(array &$form, FormStateInterface $form_state): array {
    return $form['picker'];
  }

  /**
   * AJAX callback: re-renders just the stack of autocomplete rows.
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
   * How many rows to render, resetting when the entity type changes.
   *
   * Rows hold IDs belonging to one entity type. Leaving them in place
   * across a type change would submit IDs the new type's handler cannot
   * validate, so the stack starts over instead.
   */
  private function rowCount(FormStateInterface $form_state, string $selectedType): int {
    $previousType = $form_state->get(self::ROW_TYPE_KEY);

    if ($previousType !== NULL && $previousType !== $selectedType) {
      $form_state->set(self::ROW_COUNT_KEY, 1);

      $input = $form_state->getUserInput();
      unset($input['picker']['entities']);
      $form_state->setUserInput($input);
    }

    $form_state->set(self::ROW_TYPE_KEY, $selectedType);

    return $this->rowCountValue($form_state);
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
    $entityType = $this->selectedPickerType($form_state);
    $selected = $form_state->getValue(['picker', 'entities']);
    $ids = [];

    // #tags yields a list of ['target_id' => id]; a single value can
    // arrive bare depending on how the element was populated.
    foreach (is_array($selected) ? $selected : [$selected] as $item) {
      $id = is_array($item) ? ($item['target_id'] ?? NULL) : $item;

      if ($id !== NULL && $id !== '') {
        $ids[] = $id;
      }
    }

    if ($ids === []) {
      throw new \InvalidArgumentException('Choose at least one piece of content.');
    }

    $roots = [];

    foreach ($this->entityTypeManager->getStorage($entityType)->loadMultiple($ids) as $entity) {
      $uuid = (string) $entity->uuid();

      if ($uuid !== '') {
        $roots[] = ['entity_type' => $entityType, 'uuid' => $uuid];
      }
    }

    if ($roots === []) {
      throw new \InvalidArgumentException('None of the chosen content could be loaded.');
    }

    return $roots;
  }

  /**
   * Entity types the autocomplete can meaningfully search.
   *
   * A type without a label key has nothing for the selection handler to
   * match against, so offering it would give an autocomplete that never
   * returns anything.
   *
   * @return array<string, string>
   *   Option labels keyed by entity type ID.
   */
  private function autocompletableEntityTypeOptions(): array {
    $out = [];

    foreach ($this->entityTypeManager->getDefinitions() as $id => $definition) {
      if (!$definition->entityClassImplements(ContentEntityInterface::class)) {
        continue;
      }

      if (!$definition->hasKey('label')) {
        continue;
      }

      $out[$id] = $definition->getLabel() . ' (' . $id . ')';
    }

    asort($out);

    return $out;
  }

  /**
   * The entity type the autocomplete is currently bound to.
   */
  private function selectedPickerType(FormStateInterface $form_state): string {
    $options = $this->autocompletableEntityTypeOptions();
    $picked = (string) ($form_state->getValue(['picker', 'entity_type']) ?? '');

    if ($picked !== '' && isset($options[$picked])) {
      return $picked;
    }

    return isset($options['node']) ? 'node' : (string) array_key_first($options);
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
