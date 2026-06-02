<?php

declare(strict_types=1);

namespace Drupal\content_graph\Form;

use Drupal\content_graph\Inventory\InventoryGeneratorInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * GET-method form rendered atop the inventory page.
 *
 * Submitting puts `?builder=NAME` in the URL; the controller reads
 * the query string and generates the report. Same pattern as the
 * dispatch log filter form — bookmarkable, no CSRF needed, server
 * state stays clean.
 *
 * Unavailable builders (their Drupal module isn't installed) are
 * disabled in the select with a clear "[not installed]" label so
 * operators see what's possible vs. what needs prerequisite work.
 */
final class InventoryFilterForm extends FormBase {

  public function __construct(
    private readonly InventoryGeneratorInterface $generator,
    private readonly RequestStack $requestStack,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(InventoryGeneratorInterface::class),
      $container->get('request_stack'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'content_graph_inventory_filter';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $query = $this->requestStack->getCurrentRequest()->query;
    $options = [];
    foreach ($this->generator->getSupportedBuilders() as $id => $label) {
      $options[$id] = $this->generator->isAvailable($id)
        ? $label
        : $label . ' [not installed]';
    }

    $form['#method'] = 'get';

    $form['filters'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Inventory'),
      '#attributes' => ['class' => ['container-inline']],
    ];

    $form['filters']['builder'] = [
      '#type' => 'select',
      '#title' => $this->t('Page builder'),
      '#options' => $options,
      '#default_value' => (string) $query->get('builder', ''),
      '#empty_option' => $this->t('- Select -'),
    ];

    $form['filters']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Generate report'),
    ];

    // Standard GET-form scrubbing — same as the dispatch filter.
    $form['#token'] = FALSE;
    $form['form_token'] = ['#type' => 'value', '#value' => ''];
    $form['form_id'] = ['#type' => 'value', '#value' => ''];
    $form['form_build_id'] = ['#type' => 'value', '#value' => ''];

    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * Empty — GET form; browser rebuilds the URL on submit and the
   * controller reads ?builder=... directly.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
  }

}
