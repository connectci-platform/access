<?php

declare(strict_types=1);

namespace Drupal\access_documentation\Nav;

/**
 * One entry of the flattened MkDocs navigation tree.
 */
class NavItem {

  /**
   * Constructs a NavItem.
   *
   * @param string $key
   *   Unique key: the source path, or "section:..." for a generated section.
   * @param string|null $sourcePath
   *   Markdown path relative to docs/, or NULL for a generated section.
   * @param string|null $title
   *   Title from the nav, or NULL when the entry is untitled.
   * @param string|null $parentKey
   *   Key of the parent item, or NULL for the root.
   * @param int $weight
   *   Position among siblings, starting at 0.
   */
  public function __construct(
    public readonly string $key,
    public readonly ?string $sourcePath,
    public readonly ?string $title,
    public readonly ?string $parentKey,
    public readonly int $weight,
  ) {
  }

}
