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
 * Mirrors the cgxp / cgpp Drush surface in three modes:
 *
 *   - Pick roots: comma-separated entity_type:uuid pairs (advanced
 *     operators with the IDs in hand).
 *   - Whole graph: every indexed entity.
 *   - By entity type: a subset of entity types, all entities of each.
 *
 * Preview shows the manifest counts, requires block, and warnings
 * without writing a zip. Build & download streams the package as a
 * BinaryFileResponse and deletes the temp file after the response
 * sends.
 *
 * Heavy exports should still go through Drush (cgxp --chunk-size=...)
 * because the form path runs in one HTTP request and is bounded by
 * the PHP execution time limit. The UI is convenient for moderate
 * closures, not bulk migrations.
 */
final class ContentGraphPromoteForm extends FormBase {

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
    $form['mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('Selection mode'),
      '#options' => [
        'roots' => $this->t('Pick roots (one or more entity_type:uuid pairs)'),
        'types' => $this->t('All entities of selected types'),
        'all' => $this->t('Every indexed entity (whole graph)'),
      ],
      '#default_value' => 'roots',
      '#required' => TRUE,
    ];

    $form['picker'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Choose content'),
      '#attributes' => ['id' => 'content-graph-picker'],
      '#states' => [
        'visible' => [':input[name="mode"]' => ['value' => 'roots']],
      ],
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
    $form['picker']['entity'] = [
      '#type' => 'entity_autocomplete',
      '#title' => $this->t('Find by name'),
      '#target_type' => $selectedType,
      '#description' => $this->t('Start typing a title. Chosen content is listed below.'),
    ];
    $form['picker']['add'] = [
      '#type' => 'submit',
      '#value' => $this->t('Add to list'),
      '#submit' => ['::submitAddRoot'],
      '#limit_validation_errors' => [['picker'], ['selected_roots']],
      '#ajax' => [
        'callback' => '::refreshPicker',
        'wrapper' => 'content-graph-roots',
      ],
    ];

    $form['roots_wrapper'] = [
      '#type' => 'container',
      '#attributes' => ['id' => 'content-graph-roots'],
      '#states' => [
        'visible' => [':input[name="mode"]' => ['value' => 'roots']],
      ],
    ];
    $form['roots_wrapper']['selected'] = $this->renderSelectedRoots($form_state);

    $form['roots_wrapper']['roots'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Root selectors'),
      '#description' => $this->t('Comma- or newline-separated <code>entity_type:uuid</code> pairs. Filled in by the picker above; edit directly if you already have the IDs.'),
      '#rows' => 4,
      '#default_value' => $this->rootsAsText($form_state),
    ];

    $form['entity_types'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Entity types'),
      '#options' => $this->indexableEntityTypeOptions(),
      '#states' => [
        'visible' => [':input[name="mode"]' => ['value' => 'types']],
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
      [$roots, $entityTypes] = $this->resolveSelection($form_state);
    }
    catch (\InvalidArgumentException $e) {
      $this->messenger()->addError($e->getMessage());
      $form_state->setRebuild(TRUE);
      return;
    }

    $opts = ['include_private' => (bool) $form_state->getValue('include_private')];
    if ($entityTypes !== NULL || $form_state->getValue('mode') === 'all') {
      $preview = $this->packageBuilder->previewBulk(
        entityTypes: $entityTypes,
        operatorUuid: $this->operatorUuid(),
        options: $opts,
      );
    }
    else {
      $preview = $this->packageBuilder->preview(
        roots: $roots,
        operatorUuid: $this->operatorUuid(),
        options: $opts,
      );
    }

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
      [$roots, $entityTypes] = $this->resolveSelection($form_state);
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

    $opts = ['include_private' => (bool) $form_state->getValue('include_private')];
    if ($entityTypes !== NULL || $form_state->getValue('mode') === 'all') {
      $report = $this->packageBuilder->buildBulk(
        outputPath: $tempReal,
        entityTypes: $entityTypes,
        operatorUuid: $this->operatorUuid(),
        options: $opts,
      );
    }
    else {
      $report = $this->packageBuilder->build(
        roots: $roots,
        outputPath: $tempReal,
        operatorUuid: $this->operatorUuid(),
        options: $opts,
      );
    }

    $filename = sprintf('content-graph-%s.zip', substr($report['package_uuid'], 0, 8));
    $response = new BinaryFileResponse($tempReal);
    $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename);
    $response->headers->set('Content-Type', 'application/zip');
    $response->deleteFileAfterSend(TRUE);
    $form_state->setResponse($response);
  }

  /**
   * AJAX callback: re-renders the selection list and the textarea.
   */
  public function refreshPicker(array &$form, FormStateInterface $form_state): array {
    return $form['roots_wrapper'];
  }

  /**
   * AJAX callback: re-renders the picker after a type change.
   */
  public function refreshPickerControls(array &$form, FormStateInterface $form_state): array {
    return $form['picker'];
  }

  /**
   * Adds the autocompleted entity to the selector list.
   *
   * The textarea stays the single source of truth. The picker only
   * appends to it, so hand-typed selectors survive a pick and an
   * operator who already has the IDs is never forced through the
   * widget.
   */
  public function submitAddRoot(array &$form, FormStateInterface $form_state): void {
    $form_state->setRebuild(TRUE);
    $entityType = $this->selectedPickerType($form_state);
    $id = $form_state->getValue(['picker', 'entity']);
    if ($id === NULL || $id === '') {
      $this->messenger()->addWarning($this->t('Choose a piece of content first.'));
      return;
    }
    $entity = $this->entityTypeManager->getStorage($entityType)->load($id);
    if (!$entity instanceof EntityInterface) {
      $this->messenger()->addError($this->t('That content could not be loaded.'));
      return;
    }

    $selector = $entityType . ':' . (string) $entity->uuid();
    $tokens = $this->currentRootTokens($form_state);
    if (in_array($selector, $tokens, TRUE)) {
      $this->messenger()->addStatus($this->t('@label is already in the list.', [
        '@label' => $entity->label(),
      ]));
      return;
    }
    $tokens[] = $selector;
    $this->writeRootTokens($form_state, $tokens, TRUE);
  }

  /**
   * Removes one selector from the list.
   */
  public function submitRemoveRoot(array &$form, FormStateInterface $form_state): void {
    $form_state->setRebuild(TRUE);
    $trigger = $form_state->getTriggeringElement();
    $selector = (string) ($trigger['#cg_selector'] ?? '');
    $tokens = array_values(array_filter(
      $this->currentRootTokens($form_state),
      static fn (string $token): bool => $token !== $selector,
    ));
    $this->writeRootTokens($form_state, $tokens, FALSE);
  }

  /**
   * Writes the selector list back to both the values and raw input.
   *
   * A rebuilt textarea renders from user input, not from #default_value,
   * so the raw input has to be updated too or the box would keep showing
   * what was submitted rather than the new list.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state to write through.
   * @param list<string> $tokens
   *   The selector tokens to persist.
   * @param bool $clearAutocomplete
   *   Whether to empty the autocomplete so the next pick starts fresh.
   */
  private function writeRootTokens(FormStateInterface $form_state, array $tokens, bool $clearAutocomplete): void {
    $text = implode("\n", $tokens);
    $form_state->setValue('roots', $text);
    $input = $form_state->getUserInput();
    $input['roots'] = $text;
    if ($clearAutocomplete) {
      $input['picker']['entity'] = '';
    }
    $form_state->setUserInput($input);
  }

  /**
   * Returns the selector tokens currently in play.
   *
   * @return list<string>
   *   Deduplicated `entity_type:uuid` tokens.
   */
  private function currentRootTokens(FormStateInterface $form_state): array {
    $raw = $form_state->getValue('roots');
    if (!is_string($raw)) {
      $input = $form_state->getUserInput();
      $raw = is_string($input['roots'] ?? NULL) ? $input['roots'] : '';
    }
    return $this->parseRootTokens($raw);
  }

  /**
   * Splits raw selector text into deduplicated tokens.
   *
   * @return list<string>
   *   The non-empty tokens, in the order first seen.
   */
  private function parseRootTokens(string $raw): array {
    $out = [];
    foreach (preg_split('/[\s,]+/', trim($raw)) ?: [] as $token) {
      if ($token !== '' && !in_array($token, $out, TRUE)) {
        $out[] = $token;
      }
    }
    return $out;
  }

  /**
   * Renders the current selection as text for the textarea.
   */
  private function rootsAsText(FormStateInterface $form_state): string {
    return implode("\n", $this->currentRootTokens($form_state));
  }

  /**
   * Builds the table of chosen content, each row with a remove button.
   */
  private function renderSelectedRoots(FormStateInterface $form_state): array {
    $tokens = $this->currentRootTokens($form_state);
    if ($tokens === []) {
      return ['#markup' => '<p><em>' . $this->t('Nothing chosen yet.') . '</em></p>'];
    }

    $labels = $this->resolveSelectorLabels($tokens);
    $build = [
      '#type' => 'table',
      '#header' => [$this->t('Content'), $this->t('Type'), $this->t('UUID'), ''],
    ];
    foreach ($tokens as $index => $token) {
      [$entityType, $uuid] = array_pad(explode(':', $token, 2), 2, '');
      $build[$index]['label'] = [
        '#markup' => $labels[$token] ?? '<em>' . $this->t('not found on this site') . '</em>',
      ];
      $build[$index]['type'] = ['#markup' => htmlspecialchars($entityType, ENT_QUOTES, 'UTF-8')];
      $build[$index]['uuid'] = [
        '#markup' => '<code>' . htmlspecialchars($uuid, ENT_QUOTES, 'UTF-8') . '</code>',
      ];
      $build[$index]['remove'] = [
        '#type' => 'submit',
        '#value' => $this->t('Remove'),
        // Buttons in a repeating table need distinct names or Drupal
        // cannot tell which one was pressed.
        '#name' => 'cg-remove-' . $index,
        '#cg_selector' => $token,
        '#submit' => ['::submitRemoveRoot'],
        '#limit_validation_errors' => [['picker'], ['roots']],
        '#ajax' => [
          'callback' => '::refreshPicker',
          'wrapper' => 'content-graph-roots',
        ],
      ];
    }
    return $build;
  }

  /**
   * Resolves selector tokens to display labels.
   *
   * One query per entity type rather than one per token.
   *
   * @param list<string> $tokens
   *   The selector tokens to resolve.
   *
   * @return array<string, string>
   *   Escaped labels keyed by selector token.
   */
  private function resolveSelectorLabels(array $tokens): array {
    $byType = [];
    foreach ($tokens as $token) {
      [$entityType, $uuid] = array_pad(explode(':', $token, 2), 2, '');
      if ($entityType !== '' && $uuid !== '') {
        $byType[$entityType][] = $uuid;
      }
    }

    $out = [];
    foreach ($byType as $entityType => $uuids) {
      if (!$this->entityTypeManager->hasDefinition($entityType)) {
        continue;
      }
      try {
        $entities = $this->entityTypeManager->getStorage($entityType)
          ->loadByProperties(['uuid' => array_values(array_unique($uuids))]);
      }
      catch (\Throwable) {
        continue;
      }
      foreach ($entities as $entity) {
        $label = trim((string) $entity->label());
        if ($label === '') {
          $label = sprintf('%s %s', $entityType, (string) $entity->id());
        }
        $out[$entityType . ':' . (string) $entity->uuid()] = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
      }
    }
    return $out;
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
   * Resolves the form's selection into [roots, ?entityTypes].
   *
   * @return array{0: list<array{entity_type: string, uuid: string}>, 1: list<string>|null}
   *   A tuple of the selected root descriptors and the selected entity type
   *   list, with NULL for the list when roots mode is used.
   */
  private function resolveSelection(FormStateInterface $form_state): array {
    $mode = (string) $form_state->getValue('mode');
    if ($mode === 'roots') {
      $roots = [];
      foreach ($this->parseRootTokens((string) $form_state->getValue('roots')) as $token) {
        $parts = explode(':', $token, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
          throw new \InvalidArgumentException(sprintf('Invalid root selector "%s"; expected entity_type:uuid.', $token));
        }
        $roots[] = ['entity_type' => $parts[0], 'uuid' => $parts[1]];
      }
      if ($roots === []) {
        throw new \InvalidArgumentException('At least one root selector is required.');
      }
      return [$roots, NULL];
    }
    if ($mode === 'types') {
      $selected = array_values(array_filter((array) $form_state->getValue('entity_types')));
      if ($selected === []) {
        throw new \InvalidArgumentException('Pick at least one entity type.');
      }
      return [[], $selected];
    }
    return [[], NULL];
  }

  /**
   * Builds the entity type checkbox options for content entity types.
   *
   * @return array<string, string>
   *   Option labels keyed by entity type ID.
   */
  private function indexableEntityTypeOptions(): array {
    $out = [];
    foreach ($this->entityTypeManager->getDefinitions() as $id => $definition) {
      if ($definition->entityClassImplements(ContentEntityInterface::class)) {
        $out[$id] = $definition->getLabel() . ' (' . $id . ')';
      }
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
