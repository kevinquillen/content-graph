<?php

declare(strict_types=1);

namespace Drupal\content_graph\Controller;

use Drupal\content_graph\Inventory\InventorySection;
use Drupal\content_graph\Form\InventoryFilterForm;
use Drupal\content_graph\Inventory\InventoryGeneratorInterface;
use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Renders the page-builder inventory in the admin UI.
 *
 * Same data + structure the Drush command produces — both read
 * from InventoryGenerator. Operator picks a builder from the
 * filter form; the controller generates the report and renders
 * the sections as Drupal tables underneath.
 *
 * Read-only. Safe to run in production; touches no edges, no
 * writes. Cache is set to max-age=0 because the underlying
 * projection updates on every entity save and stale UI here would
 * mislead operators planning a migration.
 */
final class InventoryController extends ControllerBase {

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
   * Renders the inventory page.
   */
  public function render(): array {
    $build = [
      'filter' => $this->formBuilder()->getForm(InventoryFilterForm::class),
      '#cache' => ['max-age' => 0],
    ];

    $request = $this->requestStack->getCurrentRequest();
    $builderId = (string) $request->query->get('builder', '');
    if ($builderId === '') {
      $build['intro'] = [
        '#markup' => '<p>' . $this->t(
          'Choose a page builder to inventory. The report is read from the current graph projection — run <code>drush cgr</code> first if the data is stale.',
        ) . '</p>',
      ];
      return $build;
    }

    $supported = $this->generator->getSupportedBuilders();
    if (!isset($supported[$builderId])) {
      $build['error'] = [
        '#markup' => '<p>' . $this->t('Unknown builder: @id', ['@id' => $builderId]) . '</p>',
      ];
      return $build;
    }
    if (!$this->generator->isAvailable($builderId)) {
      $build['error'] = [
        '#markup' => '<p>' . $this->t(
          '@builder is selected but its underlying Drupal module is not installed. Enable the module and run <code>drush cgr</code> before generating this inventory.',
          ['@builder' => $supported[$builderId]],
        ) . '</p>',
      ];
      return $build;
    }

    $report = $this->generator->generate($builderId);
    $build['report_heading'] = [
      '#markup' => '<h2>' . $this->t('@label inventory', ['@label' => $report->builderLabel]) . '</h2>',
    ];
    foreach ($report->sections as $i => $section) {
      $build['section_' . $i] = $this->renderSection($section);
    }
    return $build;
  }

  /**
   * Renders one InventorySection as a Drupal table + optional summary.
   */
  private function renderSection(InventorySection $section): array {
    return [
      '#type' => 'container',
      'title' => [
        '#markup' => '<h3>' . $section->title . '</h3>',
      ],
      'summary' => $section->summary !== NULL
        ? ['#markup' => '<p>' . $section->summary . '</p>']
        : [],
      'table' => [
        '#type' => 'table',
        '#header' => $section->headers,
        '#rows' => $section->rows,
        '#empty' => $this->t('(no rows)'),
      ],
    ];
  }

}
