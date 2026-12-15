<?php

declare(strict_types=1);

namespace Drupal\access_documentation\Render;

/**
 * The result of rendering one markdown page.
 */
class RenderedPage {

  /**
   * Constructs a RenderedPage.
   *
   * @param string $html
   *   Sanitized HTML for the page body.
   * @param string[] $warnings
   *   Human-readable problems found while rendering, such as broken links.
   */
  public function __construct(
    public readonly string $html,
    public readonly array $warnings = [],
  ) {
  }

}
