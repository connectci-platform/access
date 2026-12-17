<?php

declare(strict_types=1);

namespace Drupal\Tests\access_documentation\Unit;

use Drupal\access_documentation\DocsImportException;
use Drupal\access_documentation\Render\MarkdownRenderer;
use Drupal\Tests\UnitTestCase;

/**
 * Tests markdown rendering, sanitizing and link/image resolution.
 *
 * @coversDefaultClass \Drupal\access_documentation\Render\MarkdownRenderer
 * @group access_documentation
 */
class MarkdownRendererTest extends UnitTestCase {

  /**
   * Link map used by most tests.
   */
  protected const LINKS = [
    'guide/start.md' => '/documentation/guide-start',
    'guide/deep/page.md' => '/documentation/deep-page',
    'index.md' => '/documentation',
    'other.md' => '/documentation/other',
  ];

  /**
   * Renders with the standard maps.
   */
  protected function render(string $markdown, string $source = 'guide/start.md', array $images = []): object {
    return (new MarkdownRenderer())->render($markdown, $source, self::LINKS, $images);
  }

  /**
   * Gets the title from front matter, then H1, then nothing.
   */
  public function testGetTitle(): void {
    $r = new MarkdownRenderer();
    $this->assertSame('From FM', $r->getTitle("---\ntitle: From FM\n---\n# Heading\n"));
    $this->assertSame('Plain code & more', $r->getTitle("Intro\n\n# Plain `code` & *more*\n"));
    $this->assertSame('Setext', $r->getTitle("Setext\n======\n"));
    $this->assertNull($r->getTitle("## Only h2\ntext"));
    $this->assertNull($r->getTitle("---\nweight: 3\n---\nno heading"));
    $this->assertNull($r->getTitle(''));
    // A "# heading" in a fence is not a title.
    $this->assertNull($r->getTitle("```\n# not a title\n```\n"));
  }

  /**
   * Malformed front matter is reported as an import error.
   */
  public function testMalformedFrontMatter(): void {
    $this->expectException(DocsImportException::class);
    (new MarkdownRenderer())->render("---\ntitle: [oops\n  bad: : :\n---\nBody\n", 'a.md', [], []);
  }

  /**
   * The leading H1 is dropped and H2 gets the square classes.
   */
  public function testDropsLeadingH1(): void {
    $page = $this->render("# Title\n\nIntro.\n\n## Section\n\n### Sub\n");
    $this->assertStringNotContainsString('<h1', $page->html);
    $this->assertStringContainsString('<h2 id="section" class="colored-square colored-square-orange">', $page->html);
    $this->assertStringContainsString('<h3 id="sub">', $page->html);
    $this->assertSame([], $page->warnings);
  }

  /**
   * Front matter is stripped from the output.
   */
  public function testFrontMatterStripped(): void {
    $page = $this->render("---\ntitle: Secret meta\n---\n# T\n\nBody\n");
    $this->assertStringNotContainsString('Secret meta', $page->html);
    $this->assertStringContainsString('Body', $page->html);
  }

  /**
   * With several H1s (or a late one) headings shift down, h6 stays.
   */
  public function testMultipleH1ShiftHeadings(): void {
    $page = $this->render("# First\n\nText\n\n# Second\n\n## Sub\n\n###### Deep\n");
    $this->assertStringNotContainsString('<h1', $page->html);
    $this->assertStringContainsString('<h2 id="second" class="colored-square colored-square-orange">Second</h2>', $page->html);
    $this->assertStringContainsString('<h3 id="sub">', $page->html);
    $this->assertStringContainsString('<h6 id="deep">', $page->html);
    $page = $this->render("Opening text.\n\n# Late title\n");
    $this->assertStringNotContainsString('<h1', $page->html);
    $this->assertStringContainsString('>Late title</h2>', $page->html);
  }

  /**
   * Ids follow python-markdown's toc: slugify, duplicates get _1, _2.
   */
  public function testHeadingIds(): void {
    $page = $this->render("## Hello World!\n\n## Hello World!\n\n## Hello World!\n\n## Café Ünï — Test\n\n## !!!\n\n## ???\n\n## Snake_case  and--dash\n");
    $this->assertStringContainsString('id="hello-world"', $page->html);
    $this->assertStringContainsString('id="hello-world_1"', $page->html);
    $this->assertStringContainsString('id="hello-world_2"', $page->html);
    $this->assertStringContainsString('id="cafe-uni-test"', $page->html);
    $this->assertStringContainsString('id="_1"', $page->html);
    $this->assertStringContainsString('id="_2"', $page->html);
    $this->assertStringContainsString('id="snake_case-and-dash"', $page->html);
  }

  /**
   * The dropped H1 still counts for id numbering.
   */
  public function testDroppedH1StillReservesId(): void {
    $page = $this->render("# Overview\n\n## Overview\n");
    $this->assertStringContainsString('<h2 id="overview_1"', $page->html);
  }

  /**
   * Tables are wrapped for horizontal scrolling.
   */
  public function testTableWrapped(): void {
    $page = $this->render("| a | b |\n|---|---|\n| 1 | 2 |\n");
    $this->assertMatchesRegularExpression('#<div class="overflow-x-auto"><table>.*</table></div>#s', $page->html);
  }

  /**
   * Content in fenced code is never rewritten.
   */
  public function testCodeBlocksUntouched(): void {
    $md = "## Real\n\n```\n[x](other.md)\n# not a heading\n![i](pic.png)\n<script>alert(1)</script>\n```\n\nInline `[y](nope.md)` here.\n";
    $page = $this->render($md);
    $this->assertStringContainsString('[x](other.md)', $page->html);
    $this->assertStringContainsString('# not a heading', $page->html);
    $this->assertStringContainsString('![i](pic.png)', $page->html);
    $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $page->html);
    $this->assertStringContainsString('[y](nope.md)', $page->html);
    $this->assertSame([], $page->warnings);
    $this->assertSame(1, substr_count($page->html, '<h2'));
    $this->assertStringNotContainsString('<a ', $page->html);
    $this->assertStringNotContainsString('<img', $page->html);
  }

  /**
   * Code alone in a paragraph becomes a block; neighbors share one.
   */
  public function testCodeParagraphsBecomeBlocks(): void {
    $html = $this->render("Run:\n\n`a <b>`\n\n`c & d`\n\nThen:\n\n`e`\n")->html;
    $this->assertStringContainsString("<pre><code>a &lt;b&gt;\nc &amp; d</code></pre>", $html);
    $this->assertStringContainsString('<pre><code>e</code></pre>', $html);
    $this->assertSame(2, substr_count($html, '<pre>'));
    $this->assertStringNotContainsString('<p><code>', $html);

    // A step's command is a block inside its list item.
    $html = $this->render("1. Run:\n\n    `go`\n\n2. Done\n")->html;
    $this->assertStringContainsString('<pre><code>go</code></pre>', $html);

    // A fenced block is not merged with the paragraph after it.
    $html = $this->render("```\nx\n```\n\n`y`\n")->html;
    $this->assertStringContainsString("<pre><code>x\n</code></pre>", $html);
    $this->assertStringContainsString('<pre><code>y</code></pre>', $html);
  }

  /**
   * Code in a one-column table becomes a block, in a wider table it does not.
   */
  public function testCodeTableCells(): void {
    $html = $this->render("| Command |\n|---|\n| `ls -l` |\n")->html;
    $this->assertStringContainsString('<td><pre><code>ls -l</code></pre></td>', $html);
    $html = $this->render("| Command | Use |\n|---|---|\n| `ls` | `list` |\n")->html;
    $this->assertStringNotContainsString('<pre>', $html);
  }

  /**
   * Code within text or a list stays inline.
   */
  public function testInlineCodeStaysInline(): void {
    $markdown = "Use `ls` here.\n\n`a` `b`\n\n**`c`**\n\n- `d`\n- `e`\n\nText\n\n* `f`\n\n* `g`\n";
    $this->assertStringNotContainsString('<pre>', $this->render($markdown)->html);
  }

  /**
   * Safe external links pass through unchanged.
   */
  public function testExternalLinksKept(): void {
    $page = $this->render("[a](https://example.com/x?y=1#z) [b](http://example.com) [c](mailto:me@example.com) <https://auto.example.com>\n");
    $this->assertStringContainsString('href="https://example.com/x?y=1#z"', $page->html);
    $this->assertStringContainsString('href="http://example.com"', $page->html);
    $this->assertStringContainsString('href="mailto:me@example.com"', $page->html);
    $this->assertStringContainsString('href="https://auto.example.com"', $page->html);
    $this->assertSame([], $page->warnings);
  }

  /**
   * Local links resolve relative to the source dir, with fragments kept.
   */
  public function testLocalLinksResolved(): void {
    $md = "[a](start.md) [b](./deep/page.md#part) [c](../other.md) [d](/index.md) [e](../other.md?x=1#f) [f](deep%2Fpage.md)\n";
    $page = $this->render($md);
    $this->assertStringContainsString('href="/documentation/guide-start"', $page->html);
    $this->assertStringContainsString('href="/documentation/deep-page#part"', $page->html);
    $this->assertStringContainsString('href="/documentation/other"', $page->html);
    $this->assertStringContainsString('href="/documentation"', $page->html);
    $this->assertStringContainsString('href="/documentation/other#f"', $page->html);
    $this->assertSame(5 + 1, substr_count($page->html, '<a '));
    $this->assertSame([], $page->warnings);
  }

  /**
   * Percent-encoded names are decoded before lookup.
   */
  public function testEncodedLinkResolved(): void {
    $page = (new MarkdownRenderer())->render("[x](My%20Page.md)\n", 'a.md', ['My Page.md' => '/documentation/my'], []);
    $this->assertStringContainsString('href="/documentation/my"', $page->html);
  }

  /**
   * Fragment-only links survive only when the id exists on the page.
   */
  public function testFragmentLinks(): void {
    $page = $this->render("## Target Here\n\n[ok](#target-here) [bad](#nowhere) [enc](#target%2Dhere)\n");
    $this->assertStringContainsString('<a href="#target-here">ok</a>', $page->html);
    $this->assertStringContainsString('<a href="#target%2Dhere">enc</a>', $page->html);
    $this->assertStringNotContainsString('#nowhere', $page->html);
    $this->assertStringContainsString('bad', $page->html);
    $this->assertSame(['guide/start.md: unresolved link #nowhere'], $page->warnings);
  }

  /**
   * Empty, '#', missing and unlisted targets are unwrapped with a warning.
   */
  public function testUnresolvedLinksUnwrapped(): void {
    $page = $this->render("[empty]() [hash](#) [**bold** gone](missing.md) [rel](nolisted/x.md) [dir](guide/) [qonly](?a=1) [dots](.) [ps](//evil.example.com/x)\n");
    $this->assertStringNotContainsString('<a ', $page->html);
    $this->assertStringContainsString('<strong>bold</strong> gone', $page->html);
    $this->assertCount(8, $page->warnings);
    $this->assertContains('guide/start.md: unresolved link missing.md', $page->warnings);
    $this->assertContains('guide/start.md: unresolved link //evil.example.com/x', $page->warnings);
    $this->assertContains('guide/start.md: unresolved link #', $page->warnings);
  }

  /**
   * Links that escape docs/, including percent-encoded ones, are refused.
   */
  public function testTraversalLinks(): void {
    $page = $this->render("[a](../../etc/passwd) [b](..%2F..%2Fother.md) [c](%2e%2e/%2e%2e/other.md) [d](../../../other.md) [e](..\\..\\other.md) [f](/../other.md) [g](%2E%2E%5Cother.md) [h](a%00.md)\n", 'guide/start.md');
    $this->assertStringNotContainsString('<a ', $page->html);
    $this->assertStringNotContainsString('href', $page->html);
    $this->assertCount(8, $page->warnings);
  }

  /**
   * Unsafe schemes never reach the output.
   */
  public function testUnsafeLinks(): void {
    $md = "[a](javascript:alert(1)) [b](JaVaScRiPt:alert(1)) [c](data:text/html;base64,PHNjcmlwdD4=) [d](vbscript:x) [e](ftp://example.com/f) [f](tel:123) [g](&#106;avascript:alert(1)) [h](file:///etc/passwd) [i](java%0Ascript:alert(1)) [j](%6Aavascript:alert(1))\n";
    $page = $this->render($md);
    $this->assertDoesNotMatchRegularExpression('/href=/i', $page->html);
    $this->assertDoesNotMatchRegularExpression('/javascript|vbscript|data:/i', preg_replace('/unresolved link[^<]*/', '', $page->html));
    $this->assertCount(10, $page->warnings);
  }

  /**
   * Raw HTML and event attributes are stripped.
   */
  public function testRawHtmlStripped(): void {
    $md = "<script>alert(1)</script>\n\nText <b onclick=\"x()\">bold</b> <img src=x onerror=alert(1)> <iframe src=\"https://e.example\"></iframe>\n\n<div onmouseover=\"x()\">block</div>\n\n[l](https://example.com \"t\" onclick=\"x()\")\n\n<a href=\"javascript:alert(1)\">raw</a>\n";
    $page = $this->render($md);
    $this->assertDoesNotMatchRegularExpression('/<script|<iframe|<b[ >]|<a href="javascript/i', $page->html);
    $this->assertDoesNotMatchRegularExpression('/<img/i', $page->html);
    // Any "onclick=" left is escaped text, never inside a tag.
    $this->assertDoesNotMatchRegularExpression('/<[^>]*\\son[a-z]+\s*=/i', $page->html);
  }

  /**
   * Mapped images get the mapped URL; others are replaced by their alt text.
   */
  public function testImages(): void {
    $md = "![Alt one](img/a.png) ![Alt two](../shared/b.jpg) ![Remote](https://example.com/r.png) ![](img/missing.png) ![Data](data:image/png;base64,AAAA) ![Trav](../../../c.png) ![Dec](img/sp%20ace.png)\n";
    $page = $this->render($md, 'guide/start.md', [
      'guide/img/a.png' => '/files/a.png',
      'shared/b.jpg' => '/files/b.jpg',
      'guide/img/sp ace.png' => '/files/sp.png',
    ]);
    $this->assertStringContainsString('<img src="/files/a.png" alt="Alt one">', $page->html);
    $this->assertStringContainsString('<img src="/files/b.jpg" alt="Alt two">', $page->html);
    $this->assertStringContainsString('<img src="/files/sp.png" alt="Dec">', $page->html);
    $this->assertSame(3, substr_count($page->html, '<img'));
    $this->assertStringContainsString('Remote', $page->html);
    $this->assertStringContainsString('Trav', $page->html);
    $this->assertStringNotContainsString('example.com', $page->html);
    $this->assertStringNotContainsString('data:', $page->html);
    $this->assertCount(4, $page->warnings);
    $this->assertContains('guide/start.md: unresolved image https://example.com/r.png', $page->warnings);
  }

  /**
   * An image wrapped in a link keeps working.
   */
  public function testLinkedImage(): void {
    $page = $this->render("[![Logo](pic.png)](other.md)\n", 'a.md', ['a.md' => '/x'] + []);
    $this->assertStringContainsString('Logo', $page->html);
  }

  /**
   * Lists local raster images only, unique, resolved to docs-relative paths.
   */
  public function testGetImages(): void {
    $md = "![a](img/a.PNG) ![a again](img/a.PNG) ![b](../up/b.webp) ![svg](x.svg) ![remote](https://e.example/r.png) ![abs](/top/c.gif) ![out](../../../d.png) ![enc](my%20pic.jpeg) ![data](data:image/png;base64,AA) ![q](e.jpg?raw=1)\n\n```\n![code](code.png)\n```\n";
    $this->assertSame(
      ['guide/img/a.PNG', 'up/b.webp', 'top/c.gif', 'guide/my pic.jpeg', 'guide/e.jpg'],
      (new MarkdownRenderer())->getImages($md, 'guide/start.md')
    );
    $this->assertSame([], (new MarkdownRenderer())->getImages('No images', 'a.md'));
    $this->assertSame(['x/img.png'], (new MarkdownRenderer())->getImages("---\ntitle: T\n---\n![i](x/img.png)", 'a.md'));
  }

  /**
   * The version constant exists.
   */
  public function testVersion(): void {
    $this->assertSame(2, MarkdownRenderer::VERSION);
  }

}
