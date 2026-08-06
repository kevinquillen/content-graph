<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging;

use Drupal\Core\Config\Entity\DraggableListBuilder;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Builds the table listing staging destinations.
 *
 * Draggable, because the order is not decoration. Destinations appear in
 * this sequence wherever an operator picks one, including the bulk-form
 * dropdown on the Trash listing, which is where deletions get dispatched.
 * The first entry in a dropdown is the one chosen by accident, so being
 * able to put production last is a governance affordance.
 */
final class StagingDestinationListBuilder extends DraggableListBuilder {

  /**
   * {@inheritdoc}
   */
  protected $entitiesKey = 'destinations';

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'content_graph_staging_destination_order';
  }

  /**
   * {@inheritdoc}
   */
  public function buildHeader(): array {
    return [
      'label' => new TranslatableMarkup('Label'),
      'id' => new TranslatableMarkup('Machine name'),
      'base_url' => new TranslatableMarkup('Base URL'),
      'key_id' => new TranslatableMarkup('Auth key'),
      'flags' => new TranslatableMarkup('Flags'),
    ] + parent::buildHeader();
  }

  /**
   * {@inheritdoc}
   */
  public function buildRow(EntityInterface $entity): array {
    if (!$entity instanceof StagingDestinationInterface) {
      return parent::buildRow($entity);
    }
    $flags = [];
    if ($entity->isInsecureAllowed()) {
      $flags[] = [
        '#markup' => '<span style="background:#c00;color:#fff;padding:2px 6px;border-radius:3px;font-weight:bold;font-size:0.85em">INSECURE</span>',
      ];
    }
    if ($entity->isProtected()) {
      $flags[] = [
        '#markup' => '<span style="background:#005a8c;color:#fff;padding:2px 6px;border-radius:3px;font-weight:bold;font-size:0.85em">PROTECTED</span>',
      ];
    }
    // `label` stays a plain string: DraggableListBuilderTrait::buildForm()
    // wraps it in #plain_text itself, and pre-wrapping it renders nothing.
    // Every other cell has to be a render array, because a draggable list
    // is a form table whose cells are elements — the `['data' => …]` shape
    // belongs to #rows tables and is read as cell attributes here, which
    // is why the text disappears rather than erroring.
    $row = [];
    $row['label'] = $entity->label();
    $row['id']['#plain_text'] = $entity->id();
    $row['base_url']['#plain_text'] = $entity->getBaseUrl();
    $row['key_id']['#plain_text'] = $entity->getKeyId();
    $row['flags'] = $flags;

    return $row + parent::buildRow($entity);
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = parent::buildForm($form, $form_state);
    $form['#prefix'] = '<p>' . $this->t(
      'Destinations appear in this order wherever one is chosen, including the bulk operations on the trash listing. Order them so the least destructive is first.',
    ) . '</p>';
    return $form;
  }

}
