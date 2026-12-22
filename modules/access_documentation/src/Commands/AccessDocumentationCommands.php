<?php

namespace Drupal\access_documentation\Commands;

use Drupal\access_documentation\DocsImportException;
use Drupal\access_documentation\DocumentationImporter;
use Drupal\access_documentation\Source\DocsSourceInterface;
use Drupal\access_documentation\Source\LocalDocsSource;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for access_documentation.
 */
class AccessDocumentationCommands extends DrushCommands {

  public function __construct(
    protected DocumentationImporter $importer,
    protected DocsSourceInterface $gitHubSource,
  ) {
    parent::__construct();
  }

  /**
   * Imports the documentation into documentation pages.
   *
   * @param array $options
   *   The command options.
   *
   * @command access-documentation:import
   * @aliases adocs-import
   * @option source Directory of a local checkout to import instead of GitHub.
   * @option force Re-save every page even when nothing changed.
   * @usage drush access-documentation:import
   *   Import the configured GitHub branch.
   * @usage drush adocs-import --source=/path/to/Support-ACCESS-Docs --force
   *   Import a local checkout and re-save every page.
   */
  public function import(array $options = ['source' => NULL, 'force' => FALSE]): int {
    try {
      $source = $options['source'] ? new LocalDocsSource($options['source']) : $this->gitHubSource;
      $result = $this->importer->import($source, (bool) $options['force']);
    }
    catch (DocsImportException $e) {
      $this->logger()->error($e->getMessage());
      return self::EXIT_FAILURE;
    }
    if ($result->skipped) {
      $this->output()->writeln('Revision already imported; nothing to do. Use --force to re-save.');
    }
    else {
      $this->output()->writeln(sprintf('Created %d, updated %d, unchanged %d, unpublished %d.', $result->created, $result->updated, $result->unchanged, $result->unpublished));
    }
    foreach ($result->warnings as $warning) {
      $this->output()->writeln("Warning: $warning");
    }
    return self::EXIT_SUCCESS;
  }

}
