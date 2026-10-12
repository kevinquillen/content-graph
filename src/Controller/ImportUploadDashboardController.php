<?php

declare(strict_types=1);

namespace Drupal\content_graph\Controller;

use Drupal\content_graph\Form\ContentGraphImportForm;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\Database\Statement\FetchAs;

/**
 * Lists pending import-upload files staged for review.
 *
 * Files are staged under ContentGraphImportForm::UPLOAD_BASE_URI.
 *
 * Operator visibility: an abandoned upload (user previewed, walked
 * away) is invisible until cron's file retention sweeps it. This
 * page surfaces what's currently parked so an operator can spot
 * stale uploads, confirm ownership, or delete manually through
 * ImportUploadDeleteForm.
 *
 * Queries `file_managed` filtered by URI prefix rather than scanning
 * the filesystem — the file entity is the source of truth for owner,
 * status, and creation time. Filesystem-only entries (which shouldn't
 * happen via the form, but could from out-of-band writes) would not
 * appear here; by design, since they aren't legitimate uploads.
 */
final class ImportUploadDashboardController extends ControllerBase {

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $etm,
    private readonly DateFormatterInterface $dateFormatter,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('database'),
      $container->get('entity_type.manager'),
      $container->get('date.formatter'),
    );
  }

  /**
   * Renders the upload listing.
   */
  public function listUploads(): array {
    $base = ContentGraphImportForm::UPLOAD_BASE_URI . '/';
    $rows = $this->database->select('file_managed', 'f')
      ->fields('f', ['fid', 'uid', 'filename', 'uri', 'filesize', 'status', 'created'])
      ->condition('uri', $base . '%', 'LIKE')
      ->orderBy('created', 'DESC')
      ->execute()
      ->fetchAll(FetchAs::Associative);

    $userStorage = $this->etm->getStorage('user');
    $now = time();
    $tableRows = [];
    foreach ($rows as $row) {
      $owner = $userStorage->load($row['uid']);
      $ownerName = $owner !== NULL ? $owner->getDisplayName() : sprintf('uid=%d', $row['uid']);
      $age = $now - (int) $row['created'];
      $tableRows[] = [
        'filename' => $row['filename'],
        'owner' => $ownerName,
        'created' => $this->dateFormatter->format((int) $row['created'], 'short')
        . ' (' . $this->dateFormatter->formatInterval($age) . ' ago)',
        'size' => $this->formatBytes((int) $row['filesize']),
        'status' => ((int) $row['status'] === 1) ? 'permanent' : 'temporary',
        'uri' => $row['uri'],
        'actions' => [
          'data' => [
            '#type' => 'link',
            '#title' => $this->t('Delete'),
            '#url' => Url::fromRoute('content_graph.import_upload_delete', ['fid' => (int) $row['fid']]),
          ],
        ],
      ];
    }

    return [
      'intro' => [
        '#markup' => '<p>' . $this->t(
          'Import packages staged under <code>@base</code>. Permanent uploads stay until cron cleanup or manual delete; temporary uploads are swept after the configured retention.',
          ['@base' => ContentGraphImportForm::UPLOAD_BASE_URI],
        ) . '</p>',
      ],
      'table' => [
        '#type' => 'table',
        '#header' => [
          $this->t('Filename'),
          $this->t('Owner'),
          $this->t('Created'),
          $this->t('Size'),
          $this->t('Status'),
          $this->t('URI'),
          $this->t('Actions'),
        ],
        '#rows' => $tableRows,
        '#empty' => $this->t('No pending import uploads.'),
      ],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Human-readable size formatting.
   */
  private function formatBytes(int $bytes): string {
    if ($bytes <= 0) {
      return '—';
    }
    $units = ['B', 'KB', 'MB', 'GB'];
    $i = 0;
    $value = (float) $bytes;
    while ($value >= 1024 && $i < count($units) - 1) {
      $value /= 1024;
      $i++;
    }
    return sprintf('%.1f %s', $value, $units[$i]);
  }

}
