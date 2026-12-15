<?php

namespace Drupal\Tests\access_documentation\Kernel;

use Drupal\access_documentation\DocsImportException;
use Drupal\access_documentation\Source\DocsSourceInterface;

/**
 * An in-memory documentation source for tests.
 */
class ArrayDocsSource implements DocsSourceInterface {

  /**
   * Constructs an ArrayDocsSource.
   *
   * @param string[] $files
   *   File contents keyed by repository-relative path.
   * @param string[] $failing
   *   Paths whose fetch throws.
   */
  public function __construct(public array $files, public array $failing = []) {}

  /**
   * {@inheritdoc}
   */
  public function getRevision(): string {
    ksort($this->files);
    return hash('sha256', serialize($this->files));
  }

  /**
   * {@inheritdoc}
   */
  public function getFile(string $path, string $revision): string {
    if (in_array($path, $this->failing, TRUE)) {
      throw new DocsImportException("File $path could not be fetched.");
    }
    if (!isset($this->files[$path])) {
      throw new DocsImportException("File $path not found.", DocsImportException::NOT_FOUND);
    }
    return $this->files[$path];
  }

}
