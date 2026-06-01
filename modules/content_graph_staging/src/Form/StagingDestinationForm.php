<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Form;

use Drupal\content_graph_staging\StagingDestinationInterface;
use Drupal\Core\Entity\EntityForm;
use Drupal\Core\Form\FormStateInterface;

/**
 * Add/edit form for StagingDestination config entities.
 */
final class StagingDestinationForm extends EntityForm {

  /**
   * {@inheritdoc}
   */
  public function form(array $form, FormStateInterface $form_state): array {
    $form = parent::form($form, $form_state);
    $entity = $this->entity;
    if (!$entity instanceof StagingDestinationInterface) {
      return $form;
    }

    $form['label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Label'),
      '#default_value' => $entity->label() ?? '',
      '#required' => TRUE,
      '#description' => $this->t('Shown to editors in the destination picker. e.g. "Production", "Acme staging", "QA".'),
    ];

    $form['id'] = [
      '#type' => 'machine_name',
      '#default_value' => $entity->id() ?? '',
      '#machine_name' => [
        'exists' => '\\Drupal\\content_graph_staging\\Entity\\StagingDestination::load',
      ],
      '#disabled' => !$entity->isNew(),
    ];

    $form['base_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Base URL'),
      '#default_value' => $entity->getBaseUrl(),
      '#required' => TRUE,
      '#description' => $this->t('e.g. <code>https://staging.example.com</code>. The dispatcher appends <code>/content-graph/import-async</code>.'),
    ];

    $form['auth_username'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Auth username'),
      '#default_value' => $entity->getAuthUsername(),
      '#required' => TRUE,
      '#description' => $this->t('Drupal account on the remote site with the "apply content graph imports" permission.'),
    ];

    $form['key_id'] = [
      '#type' => 'key_select',
      '#title' => $this->t('Auth password key'),
      '#default_value' => $entity->getKeyId(),
      '#required' => TRUE,
      '#key_filters' => ['type' => 'authentication'],
      '#description' => $this->t('Key module key holding the remote account\'s password. Configure keys at <a href=":url">@url</a>.', [
        ':url' => '/admin/config/system/keys',
        '@url' => '/admin/config/system/keys',
      ]),
    ];

    $form['timeout_seconds'] = [
      '#type' => 'number',
      '#title' => $this->t('Push timeout (seconds)'),
      '#default_value' => $entity->getTimeoutSeconds(),
      '#min' => 1,
      '#max' => 3600,
      '#description' => $this->t('Per-push HTTP timeout. Increase for large media exports.'),
    ];

    $form['insecure_allowed'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Allow insecure TLS'),
      '#default_value' => $entity->isInsecureAllowed(),
      '#description' => $this->t('Skip TLS verification. Only enable for trusted local environments. ADR 0002 §7 documents the security consequences.'),
    ];

    $form['protected'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Protected destination'),
      '#default_value' => $entity->isProtected(),
      '#description' => $this->t('When enabled, dispatching to this destination requires the <em>dispatch to protected destinations</em> permission in addition to the basic send permission. Use for production-grade environments.'),
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function save(array $form, FormStateInterface $form_state): int {
    $result = parent::save($form, $form_state);
    $this->messenger()->addStatus($this->t('Saved destination %label.', ['%label' => $this->entity->label()]));
    $form_state->setRedirectUrl($this->entity->toUrl('collection'));
    return $result;
  }

}
