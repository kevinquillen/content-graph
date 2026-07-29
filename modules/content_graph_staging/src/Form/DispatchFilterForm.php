<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Filter form rendered above the dispatch log listing.
 *
 * Uses #method => 'get' so submit puts the filter values in the URL
 * query string — bookmarkable, no CSRF needed, and the controller
 * just reads them out of the Request.
 */
final class DispatchFilterForm extends FormBase {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly RequestStack $requestStack,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('request_stack'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'content_graph_staging_dispatch_filter';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $query = $this->requestStack->getCurrentRequest()->query;

    $form['#method'] = 'get';

    $form['filters'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Filter'),
      '#attributes' => ['class' => ['container-inline']],
    ];

    $form['filters']['destination_id'] = [
      '#type' => 'select',
      '#title' => $this->t('Destination'),
      '#options' => ['' => $this->t('- Any -')] + $this->destinationOptions(),
      '#default_value' => (string) $query->get('destination_id', ''),
    ];

    $form['filters']['status'] = [
      '#type' => 'select',
      '#title' => $this->t('Status'),
      '#options' => [
        '' => $this->t('- Any -'),
        'sent' => $this->t('Sent'),
        'failed' => $this->t('Failed'),
      ],
      '#default_value' => (string) $query->get('status', ''),
    ];

    $form['filters']['uid'] = [
      '#type' => 'number',
      '#title' => $this->t('User UID'),
      '#min' => 0,
      '#default_value' => $query->get('uid') !== NULL ? (int) $query->get('uid') : NULL,
    ];

    $form['filters']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Apply'),
    ];

    // Drupal's GET-method forms POST-redirect by default, which strips
    // the query args. Tell the form system to use a literal submit
    // (which lets the browser do the GET on its own).
    $form['#token'] = FALSE;
    $form['form_token'] = ['#type' => 'value', '#value' => ''];
    $form['form_id'] = ['#type' => 'value', '#value' => ''];
    $form['form_build_id'] = ['#type' => 'value', '#value' => ''];

    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * Empty — GET-method form, nothing to do server-side. The browser
   * submits the query string and the controller reads it out.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
  }

  /**
   * Builds the destination filter select options.
   *
   * @return array<string, string>
   *   Destination machine name keyed to human label, sorted by label.
   */
  private function destinationOptions(): array {
    $storage = $this->entityTypeManager->getStorage('staging_destination');
    $options = [];
    foreach ($storage->loadMultiple() as $id => $destination) {
      $options[(string) $id] = (string) $destination->label();
    }
    asort($options);
    return $options;
  }

}
