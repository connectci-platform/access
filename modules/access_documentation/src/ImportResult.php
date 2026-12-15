<?php

namespace Drupal\access_documentation;

/**
 * Counts and warnings from one documentation import.
 */
class ImportResult {

  /**
   * Constructs an ImportResult.
   *
   * @param int $created
   *   Pages created.
   * @param int $updated
   *   Pages saved with changes.
   * @param int $unchanged
   *   Pages left alone.
   * @param int $unpublished
   *   Pages unpublished because they left the navigation.
   * @param bool $skipped
   *   TRUE when the source revision was already imported.
   * @param string[] $warnings
   *   Problems that did not stop the import.
   */
  public function __construct(
    public readonly int $created = 0,
    public readonly int $updated = 0,
    public readonly int $unchanged = 0,
    public readonly int $unpublished = 0,
    public readonly bool $skipped = FALSE,
    public readonly array $warnings = [],
  ) {}

}
