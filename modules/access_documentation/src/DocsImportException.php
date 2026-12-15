<?php

declare(strict_types=1);

namespace Drupal\access_documentation;

/**
 * Thrown when documentation source cannot be fetched, parsed, or trusted.
 */
class DocsImportException extends \RuntimeException {

  /**
   * Exception code for a file that does not exist in the source.
   */
  const NOT_FOUND = 404;

}
