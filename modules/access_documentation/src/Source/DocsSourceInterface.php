<?php

namespace Drupal\access_documentation\Source;

/**
 * A place the documentation repository can be read from.
 */
interface DocsSourceInterface {

  /**
   * Gets an identifier that changes when any documentation file changes.
   *
   * @return string
   *   The revision.
   *
   * @throws \Drupal\access_documentation\DocsImportException
   */
  public function getRevision(): string;

  /**
   * Reads one file.
   *
   * @param string $path
   *   Path relative to the repository root, e.g. 'docs/Login/index.md'.
   * @param string $revision
   *   A value returned by getRevision().
   *
   * @return string
   *   The file contents.
   *
   * @throws \Drupal\access_documentation\DocsImportException
   */
  public function getFile(string $path, string $revision): string;

}
