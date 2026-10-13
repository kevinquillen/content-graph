<?php

declare(strict_types=1);

namespace Drupal\content_graph_bulk;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\content_graph\Access\PackageAccessChecker;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Psr\Log\LoggerInterface;

/**
 * Assembles a promotion package inside a batch.
 *
 * The build itself is one call into the packager, so this is not a
 * chunked batch: the closure walk, serialization and zip write happen
 * in a single operation. What batch buys is a request of its own with
 * its own time limit, a progress screen instead of a hung form submit,
 * and a finished callback that can hand back a download link, which a
 * bulk-form submit cannot do.
 *
 * Packages land in private:// for the same reason import uploads do:
 * they contain arbitrary content, including unpublished and trashed
 * material, and public:// would expose them to anyone who guesses the
 * path.
 *
 * Access is checked again when the build runs, not only when the form
 * queued it. The batch runs in a later request, possibly much later if
 * it is resumed, and the closure is walked afresh, so references,
 * permissions and private-file access may all have changed since.
 */
final class PackageBatch {

  use StringTranslationTrait;

  /**
   * Directory holding built packages awaiting download.
   */
  public const OUTPUT_DIR_URI = 'private://cg-promote';

  /**
   * Tempstore-ish key under which the finished path is handed back.
   */
  public const RESULT_KEY = 'content_graph_bulk_package';

  public function __construct(
    private readonly ContentPackageBuilderInterface $packageBuilder,
    private readonly FileSystemInterface $fileSystem,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountInterface $currentUser,
    private readonly LoggerInterface $logger,
    private readonly PackageAccessChecker $packageAccess,
  ) {
  }

  /**
   * Builds the batch definition for a selection.
   *
   * @param list<array{entity_type: string, uuid: string}> $roots
   *   The selected entities, as package roots.
   * @param bool $includePrivate
   *   Whether to include private:// asset bytes.
   *
   * @return array
   *   A batch definition for batch_set().
   */
  public function definition(array $roots, bool $includePrivate): array {
    return [
      'title' => $this->t('Building promotion package'),
      'init_message' => $this->t('Walking the closure from @n selected item(s).', [
        '@n' => count($roots),
      ]),
      'progress_message' => $this->t('Assembling the package.'),
      'error_message' => $this->t('The package could not be built.'),
      'operations' => [
        [[self::class, 'runBuild'], [$roots, $includePrivate]],
      ],
      'finished' => [self::class, 'finished'],
    ];
  }

  /**
   * Batch operation: builds the package.
   *
   * Static because Drupal serializes batch operation callbacks into the
   * queue, so the service is fetched rather than captured.
   *
   * @param list<array{entity_type: string, uuid: string}> $roots
   *   The package roots.
   * @param bool $includePrivate
   *   Whether to include private:// asset bytes.
   * @param array|\ArrayAccess $context
   *   The batch context.
   */
  public static function runBuild(array $roots, bool $includePrivate, &$context): void {
    \Drupal::service(self::class)->build($roots, $includePrivate, $context);
  }

  /**
   * Performs the build, recording its outcome on the batch context.
   *
   * @param list<array{entity_type: string, uuid: string}> $roots
   *   The package roots.
   * @param bool $includePrivate
   *   Whether to include private:// asset bytes.
   * @param array|\ArrayAccess $context
   *   The batch context.
   */
  public function build(array $roots, bool $includePrivate, &$context): void {
    if ($roots === []) {
      $context['results']['error'] = (string) $this->t('Nothing was selected.');
      return;
    }

    if (!$this->currentUser->hasPermission('export content graph packages')) {
      $context['results']['error'] = (string) $this->t('You no longer have permission to export packages.');
      return;
    }

    $problems = $this->packageAccess->problems($roots, $this->currentUser, $includePrivate);
    if ($problems !== []) {
      $context['results']['error'] = implode(' ', $problems);
      return;
    }

    // prepareDirectory() takes its first argument by reference, so this
    // cannot be an inline assignment.
    $directory = self::OUTPUT_DIR_URI;
    if (!$this->fileSystem->prepareDirectory(
      $directory,
      FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS,
    )) {
      // Same posture as the import form: refuse rather than fall back to
      // a web-reachable location, since a package can carry unpublished
      // and trashed content.
      $context['results']['error'] = (string) $this->t(
        'Private file storage is not available, so the package cannot be written safely. Set @setting in settings.php, then rebuild the cache.',
        ['@setting' => '$settings[\'file_private_path\']'],
      );
      return;
    }

    // Not FileSystem::tempnam(): it resolves the scheme to the stream
    // wrapper's base path and discards the subdirectory, so packages
    // would land in the private root rather than in cg-promote.
    $realDir = $this->fileSystem->realpath($directory);
    if ($realDir === FALSE) {
      $context['results']['error'] = (string) $this->t('Could not resolve the package directory.');
      return;
    }
    $real = sprintf('%s/cg-package-%s.zip', $realDir, bin2hex(random_bytes(8)));

    try {
      $report = $this->packageBuilder->build(
        roots: $roots,
        outputPath: $real,
        operatorUuid: $this->operatorUuid(),
        options: ['include_private' => $includePrivate],
      );
    }
    catch (\Throwable $exception) {
      // The detail carries absolute filesystem paths, so it goes to the
      // log and the operator gets a generic message.
      $this->logger->error('Bulk promote failed: @message', ['@message' => $exception->getMessage()]);
      $context['results']['error'] = (string) $this->t('The package could not be built. The details have been logged.');
      @unlink($real);
      return;
    }

    $context['results']['path'] = $real;
    $context['results']['filename'] = sprintf(
      'content-graph-%s.zip',
      substr((string) ($report['package_uuid'] ?? 'package'), 0, 8),
    );
    $context['results']['counts'] = $report['counts'] ?? [];
    $context['results']['warnings'] = $report['warnings'] ?? [];
    $context['results']['skipped'] = $report['skipped'] ?? [];
    $context['message'] = $this->t('Package written.');
  }

  /**
   * Batch finished callback: reports the outcome and offers the file.
   *
   * @param bool $success
   *   Whether the batch completed without an uncaught error.
   * @param array $results
   *   The accumulated batch results.
   * @param array $operations
   *   Operations that did not complete.
   */
  public static function finished(bool $success, array $results, array $operations): void {
    $messenger = \Drupal::messenger();

    if (!$success || isset($results['error'])) {
      $messenger->addError($results['error'] ?? (string) new TranslatableMarkup(
        'The package could not be built.',
      ));
      return;
    }

    $path = $results['path'] ?? NULL;
    if (!is_string($path) || !is_file($path)) {
      $messenger->addError((string) new TranslatableMarkup(
        'The build reported success but produced no file.',
      ));
      return;
    }

    // Handed over in the session rather than by path in the URL, so the
    // download route cannot be pointed at an arbitrary file on disk.
    \Drupal::service('tempstore.private')
      ->get(self::RESULT_KEY)
      ->set('package', [
        'path' => $path,
        'filename' => $results['filename'] ?? 'content-graph.zip',
      ]);

    $counts = $results['counts'] ?? [];
    $messenger->addStatus(t(
      'Package built: @entities entities, @assets assets. <a href=":url">Download it</a>.',
      [
        '@entities' => $counts['entities'] ?? 0,
        '@assets' => $counts['assets'] ?? 0,
        ':url' => Url::fromRoute('content_graph_bulk.download')->toString(),
      ],
    ));

    foreach (array_slice($results['warnings'] ?? [], 0, 10) as $warning) {
      $messenger->addWarning((string) $warning);
    }
    $extra = count($results['warnings'] ?? []) - 10;
    if ($extra > 0) {
      $messenger->addWarning(t('@n further warning(s) not shown.', ['@n' => $extra]));
    }
  }

  /**
   * The current user's UUID, for manifest attribution.
   */
  private function operatorUuid(): ?string {
    $account = $this->entityTypeManager->getStorage('user')->load($this->currentUser->id());
    return $account instanceof EntityInterface ? (string) $account->uuid() : NULL;
  }

}
