<?php

declare(strict_types=1);

namespace Drupal\Tests\access_documentation\Unit;

use Drupal\access_documentation\DocsImportException;
use Drupal\access_documentation\Nav\NavParser;
use Drupal\Tests\UnitTestCase;

/**
 * Tests flattening of the mkdocs.yml nav.
 *
 * @coversDefaultClass \Drupal\access_documentation\Nav\NavParser
 * @group access_documentation
 */
class NavParserTest extends UnitTestCase {

  /**
   * Parses a nav given as YAML lines.
   */
  protected function parse(string $nav): array {
    return (new NavParser())->parse("site_name: Test\nnav:\n" . $nav);
  }

  /**
   * Summarizes items as key => parent|weight|title|source.
   */
  protected function summary(array $items): array {
    $out = [];
    foreach ($items as $key => $item) {
      $this->assertSame($key, $item->key);
      $out[$key] = [$item->parentKey, $item->weight, $item->title, $item->sourcePath];
    }
    return $out;
  }

  /**
   * Titled, untitled and nested entries get parents and weights.
   */
  public function testBasicTree(): void {
    $items = $this->parse(<<<'YAML'
  - Welcome: index.md
  - Setup:
    - Install: setup/install.md
    - setup/config.md
  - guide.md
YAML);
    $this->assertSame([
      'index.md' => [NULL, 0, 'Welcome', 'index.md'],
      'section:setup' => ['index.md', 0, 'Setup', NULL],
      'setup/install.md' => ['section:setup', 0, 'Install', 'setup/install.md'],
      'setup/config.md' => ['section:setup', 1, NULL, 'setup/config.md'],
      'guide.md' => ['index.md', 1, NULL, 'guide.md'],
    ], $this->summary($items));
    $this->assertSame(array_keys($items), array_keys($items));
  }

  /**
   * The root may appear anywhere but is returned first.
   */
  public function testRootMovedFirst(): void {
    $items = $this->parse("  - A: a.md\n  - Home: index.md\n  - B: b.md\n");
    $this->assertSame(['index.md', 'a.md', 'b.md'], array_keys($items));
    $this->assertSame(0, $items['a.md']->weight);
    $this->assertSame(1, $items['b.md']->weight);
  }

  /**
   * An untitled index child makes the section itself that page.
   */
  public function testSectionWithIndexPage(): void {
    $items = $this->parse(<<<'YAML'
  - index.md
  - Tools:
    - tools/one.md
    - tools/index.md
    - Two: tools/two.md
YAML);
    $this->assertSame([
      'index.md' => [NULL, 0, NULL, 'index.md'],
      'tools/index.md' => ['index.md', 0, 'Tools', 'tools/index.md'],
      'tools/one.md' => ['tools/index.md', 0, NULL, 'tools/one.md'],
      'tools/two.md' => ['tools/index.md', 1, 'Two', 'tools/two.md'],
    ], $this->summary($items));
  }

  /**
   * A titled index.md child is an ordinary page, so the section is generated.
   */
  public function testTitledIndexChildIsOrdinary(): void {
    $items = $this->parse("  - index.md\n  - Tools:\n    - Overview: tools/index.md\n");
    $this->assertSame(['index.md', 'section:tools', 'tools/index.md'], array_keys($items));
    $this->assertSame('section:tools', $items['tools/index.md']->parentKey);
  }

  /**
   * Nested sections build the key from all section titles above.
   */
  public function testNestedSections(): void {
    $items = $this->parse(<<<'YAML'
  - index.md
  - Top Level:
    - Mid Level!:
      - Deep: a/deep.md
    - Indexed:
      - a/idx/index.md
      - Leaf: a/idx/leaf.md
      - Inner Group:
        - x/y.md
YAML);
    $this->assertSame([
      'index.md',
      'section:top-level',
      'section:top-level/mid-level',
      'a/deep.md',
      'a/idx/index.md',
      'a/idx/leaf.md',
      'section:top-level/indexed/inner-group',
      'x/y.md',
    ], array_keys($items));
    $this->assertSame('section:top-level/mid-level', $items['a/deep.md']->parentKey);
    $this->assertSame('section:top-level', $items['a/idx/index.md']->parentKey);
    $this->assertSame(1, $items['a/idx/index.md']->weight);
    $this->assertSame('a/idx/index.md', $items['section:top-level/indexed/inner-group']->parentKey);
    // The consumed index takes no slot: the leaf is first, the group second.
    $this->assertSame(0, $items['a/idx/leaf.md']->weight);
    $this->assertSame(1, $items['section:top-level/indexed/inner-group']->weight);
  }

  /**
   * External URLs are skipped, at any depth.
   */
  public function testExternalUrlsSkipped(): void {
    $items = $this->parse(<<<'YAML'
  - index.md
  - Elsewhere: https://example.com/page
  - Docs:
    - Ext: http://example.com/x
    - Local: local.md
YAML);
    $this->assertSame(['index.md', 'section:docs', 'local.md'], array_keys($items));
    $this->assertSame(0, $items['local.md']->weight);
  }

  /**
   * Unknown YAML tags elsewhere in the file do not break parsing.
   */
  public function testCustomTagsTolerated(): void {
    $items = (new NavParser())->parse("markdown_extensions:\n  - pymdownx.emoji:\n      emoji_index: !!python/name:foo.bar\nnav:\n  - index.md\n");
    $this->assertSame(['index.md'], array_keys($items));
  }

  /**
   * Invalid input throws DocsImportException.
   *
   * @dataProvider invalidProvider
   */
  public function testInvalid(string $yaml): void {
    $this->expectException(DocsImportException::class);
    (new NavParser())->parse($yaml);
  }

  /**
   * Provides invalid mkdocs.yml contents.
   */
  public static function invalidProvider(): array {
    return [
      'malformed yaml' => ["nav:\n  - [unclosed\n  : x: : y\n"],
      'tab indentation' => ["nav:\n\t- index.md\n"],
      'empty' => [''],
      'scalar' => ['just text'],
      'no nav' => ["site_name: x\n"],
      'nav not a list' => ["nav:\n  a: b.md\n"],
      'nav is a string' => ["nav: index.md\n"],
      'no root' => ["nav:\n  - A: a.md\n"],
      'root nested only' => ["nav:\n  - S:\n    - index.md\n    - a.md\n"],
      'duplicate page' => ["nav:\n  - index.md\n  - a.md\n  - B: a.md\n"],
      'duplicate root' => ["nav:\n  - index.md\n  - Again: index.md\n"],
      'duplicate section' => ["nav:\n  - index.md\n  - S:\n    - a.md\n  - S:\n    - b.md\n"],
      'absolute' => ["nav:\n  - index.md\n  - /etc/x.md\n"],
      'dotdot' => ["nav:\n  - index.md\n  - a/../../x.md\n"],
      'dotdot first' => ["nav:\n  - index.md\n  - ../x.md\n"],
      'backslash' => ["nav:\n  - index.md\n  - 'a\\b.md'\n"],
      'nul' => ["nav:\n  - index.md\n  - \"a\\0.md\"\n"],
      'not markdown' => ["nav:\n  - index.md\n  - a.txt\n"],
      'nested bad path' => ["nav:\n  - index.md\n  - S:\n    - ../a.md\n"],
      'multi key entry' => ["nav:\n  - index.md\n  - A: a.md\n    B: b.md\n"],
      'null value' => ["nav:\n  - index.md\n  - A:\n"],
    ];
  }

}
