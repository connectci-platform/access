<?php

namespace Drupal\access_documentation\Source;

use Drupal\access_documentation\DocsImportException;

/**
 * Reads the documentation from a local checkout.
 */
class LocalDocsSource implements DocsSourceInterface {

  /**
   * The resolved checkout directory.
   */
  protected string $root;

  /**
   * Constructs a LocalDocsSource.
   *
   * @param string $directory
   *   The checkout directory, containing mkdocs.yml and docs/.
   */
  public function __construct(string $directory) {
    $root = realpath($directory);
    if ($root === FALSE || !is_dir($root)) {
      throw new DocsImportException("Documentation directory $directory does not exist.");
    }
    $this->root = $root;
  }

  /**
   * {@inheritdoc}
   */
  public function getRevision(): string {
    $files = ['mkdocs.yml' => $this->root . '/mkdocs.yml'];
    if (!is_file($files['mkdocs.yml'])) {
      throw new DocsImportException('mkdocs.yml not found in ' . $this->root);
    }
    $docs = $this->root . '/docs';
    if (is_dir($docs)) {
      $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($docs, \FilesystemIterator::SKIP_DOTS));
      foreach ($iterator as $file) {
        if ($file->isFile()) {
          $files['docs/' . substr($file->getPathname(), strlen($docs) + 1)] = $file->getPathname();
        }
      }
    }
    ksort($files, SORT_STRING);
    $context = hash_init('sha256');
    foreach ($files as $relative => $absolute) {
      // Hashing the content hash keeps path and content unambiguous.
      hash_update($context, $relative . "\0" . hash_file('sha256', $absolute) . "\0");
    }
    return hash_final($context);
  }

  /**
   * {@inheritdoc}
   */
  public function getFile(string $path, string $revision): string {
    $real = str_contains($path, "\0") ? FALSE : realpath($this->root . '/' . $path);
    if ($real === FALSE || !is_file($real) || !str_starts_with($real, $this->root . DIRECTORY_SEPARATOR)) {
      throw new DocsImportException("File $path not found in the documentation directory.", DocsImportException::NOT_FOUND);
    }
    $contents = file_get_contents($real);
    if ($contents === FALSE) {
      throw new DocsImportException("File $path could not be read.");
    }
    return $contents;
  }

}
