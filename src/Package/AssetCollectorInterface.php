<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

/**
 * Collects binary assets that ship inside a promotion package.
 */
interface AssetCollectorInterface {

  /**
   * Resolves file entities to package-ready Asset records.
   *
   * Files using the `private://` scheme are skipped by default and surfaced
   * as warnings. The caller can opt into private files via the parameter.
   * Unreadable, missing, or zero-size files always produce warnings.
   *
   * @param iterable<\Drupal\file\FileInterface> $files
   *   File entities discovered by the graph closure.
   * @param bool $includePrivate
   *   When TRUE, private:// scheme files are collected instead of skipped.
   *   Reserved for break-glass operator overrides; default keeps them out
   *   so accidental exfiltration cannot happen.
   *
   * @return array{
   *   assets: list<\Drupal\content_graph\Package\Asset>,
   *   warnings: list<string>,
   *   }
   */
  public function collect(iterable $files, bool $includePrivate = FALSE): array;

}
