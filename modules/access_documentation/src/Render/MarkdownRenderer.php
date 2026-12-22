<?php

declare(strict_types=1);

namespace Drupal\access_documentation\Render;

use Drupal\access_documentation\DocsImportException;
use Drupal\Component\Utility\Html;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\FrontMatter\Exception\InvalidFrontMatterException;
use League\CommonMark\Extension\FrontMatter\FrontMatterExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Renderer\HtmlRenderer;

/**
 * Renders untrusted MkDocs markdown into sanitized HTML for a Drupal node.
 *
 * The markdown comes from a third-party repository and is published on a
 * public site, so raw HTML is stripped and every link and image is resolved
 * against an allow-list (the link and image maps) instead of being trusted.
 */
class MarkdownRenderer {

  /**
   * Bumped whenever the output changes, so unchanged sources get re-rendered.
   */
  const VERSION = 2;

  /**
   * Image extensions that may be imported (no SVG: it can carry script).
   */
  protected const IMAGE_EXTENSIONS = ['png', 'jpg', 'jpeg', 'gif', 'webp'];

  /**
   * Returns the page title: front matter `title`, else the first H1.
   *
   * @param string $markdown
   *   The markdown source.
   *
   * @return string|null
   *   The title, or NULL when there is none.
   */
  public function getTitle(string $markdown): ?string {
    [$body, $frontMatter] = $this->split($markdown);
    $title = is_array($frontMatter) ? ($frontMatter['title'] ?? NULL) : NULL;
    if (is_string($title) && trim($title) !== '') {
      return trim($title);
    }
    foreach ($this->parseBody($body)->iterator() as $node) {
      if ($node instanceof Heading && $node->getLevel() === 1) {
        $text = trim(preg_replace('/\s+/', ' ', $this->plainText($node)));
        return $text === '' ? NULL : $text;
      }
    }
    return NULL;
  }

  /**
   * Lists the local images a page references.
   *
   * @param string $markdown
   *   The markdown source.
   * @param string $sourcePath
   *   Path of the page relative to docs/.
   *
   * @return string[]
   *   Unique docs-relative paths of png/jpg/jpeg/gif/webp images.
   */
  public function getImages(string $markdown, string $sourcePath): array {
    [$body] = $this->split($markdown);
    $paths = [];
    foreach ($this->parseBody($body)->iterator() as $node) {
      if (!$node instanceof Image) {
        continue;
      }
      $path = $this->resolveLocal($node->getUrl(), $sourcePath);
      if ($path !== NULL && in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, TRUE)) {
        $paths[$path] = $path;
      }
    }
    return array_values($paths);
  }

  /**
   * Renders a page.
   *
   * @param string $markdown
   *   The markdown source.
   * @param string $sourcePath
   *   Path of the page relative to docs/.
   * @param array $linkMap
   *   Docs-relative .md path => site path.
   * @param array $imageMap
   *   Docs-relative image path => URL.
   *
   * @return \Drupal\access_documentation\Render\RenderedPage
   *   The sanitized HTML and any warnings.
   */
  public function render(string $markdown, string $sourcePath, array $linkMap, array $imageMap): RenderedPage {
    [$body] = $this->split($markdown);
    $document = $this->parseBody($body);
    $environment = $this->environment();
    $rawHtml = (new HtmlRenderer($environment))->renderDocument($document)->getContent();

    $dom = Html::load($rawHtml);
    $xpath = new \DOMXPath($dom);
    $warnings = [];

    $ids = $this->assignHeadingIds($xpath);
    $this->normalizeHeadings($dom, $xpath);
    foreach ($xpath->query('//h2') as $h2) {
      $h2->setAttribute('class', 'colored-square colored-square-orange');
    }
    $this->wrapCodeBlocks($dom, $xpath);
    foreach (iterator_to_array($xpath->query('//table')) as $table) {
      $wrapper = $dom->createElement('div');
      $wrapper->setAttribute('class', 'overflow-x-auto');
      $table->parentNode->replaceChild($wrapper, $table);
      $wrapper->appendChild($table);
    }

    foreach (iterator_to_array($xpath->query('//img')) as $img) {
      $src = $img->getAttribute('src');
      $path = $this->resolveLocal($src, $sourcePath);
      if ($path !== NULL && isset($imageMap[$path])) {
        $img->setAttribute('src', (string) $imageMap[$path]);
        continue;
      }
      $warnings[] = $sourcePath . ': unresolved image ' . $src;
      if ($img->getAttribute('alt') !== '') {
        $img->parentNode->replaceChild($dom->createTextNode($img->getAttribute('alt')), $img);
      }
      else {
        $img->parentNode->removeChild($img);
      }
    }

    foreach (iterator_to_array($xpath->query('//a')) as $a) {
      $href = $a->getAttribute('href');
      $new = $this->resolveLink($href, $sourcePath, $linkMap, $ids);
      if ($new !== NULL) {
        $a->setAttribute('href', $new);
        continue;
      }
      $warnings[] = $sourcePath . ': unresolved link ' . $href;
      while ($a->firstChild) {
        $a->parentNode->insertBefore($a->firstChild, $a);
      }
      $a->parentNode->removeChild($a);
    }

    // Defense in depth: the markdown parser cannot emit these, but the output
    // must never carry event handlers whatever the parser does.
    foreach (iterator_to_array($xpath->query('//@*[starts-with(name(), "on")]')) as $attribute) {
      $attribute->ownerElement->removeAttributeNode($attribute);
    }

    return new RenderedPage(Html::serialize($dom), $warnings);
  }

  /**
   * Builds the CommonMark environment.
   */
  protected function environment(): Environment {
    $environment = new Environment([
      'html_input' => 'strip',
      'allow_unsafe_links' => FALSE,
      'max_nesting_level' => 50,
    ]);
    $environment->addExtension(new CommonMarkCoreExtension());
    $environment->addExtension(new GithubFlavoredMarkdownExtension());
    return $environment;
  }

  /**
   * Splits front matter from the body.
   *
   * @return array
   *   A [body, frontMatter] pair; frontMatter is whatever the YAML held.
   */
  protected function split(string $markdown): array {
    try {
      $result = (new FrontMatterExtension())->getFrontMatterParser()->parse($markdown);
    }
    catch (InvalidFrontMatterException $e) {
      throw new DocsImportException('Invalid front matter: ' . $e->getMessage(), 0, $e);
    }
    return [$result->getContent(), $result->getFrontMatter()];
  }

  /**
   * Parses markdown (without front matter) into a document.
   */
  protected function parseBody(string $body): Document {
    return (new MarkdownParser($this->environment()))->parse($body);
  }

  /**
   * Collects the plain text under a node.
   */
  protected function plainText(Node $node): string {
    $text = '';
    foreach ($node->iterator() as $child) {
      if ($child instanceof Text || $child instanceof Code) {
        $text .= $child->getLiteral();
      }
    }
    return $text;
  }

  /**
   * Gives every heading an id the way python-markdown's toc does.
   *
   * Ids are numbered across the whole original page, including an H1 that is
   * dropped later, so "#foo_1" links written for MkDocs still match.
   *
   * @return string[]
   *   The ids, as keys.
   */
  protected function assignHeadingIds(\DOMXPath $xpath): array {
    $used = [];
    foreach ($xpath->query('//h1|//h2|//h3|//h4|//h5|//h6') as $heading) {
      $id = $this->slugify($heading->textContent);
      while (isset($used[$id]) || $id === '') {
        $id = preg_match('/^(.*)_([0-9]+)$/', $id, $m) ? $m[1] . '_' . ((int) $m[2] + 1) : $id . '_1';
      }
      $used[$id] = TRUE;
      $heading->setAttribute('id', $id);
    }
    return $used;
  }

  /**
   * Drops the leading H1 and demotes the rest if more H1s remain.
   */
  protected function normalizeHeadings(\DOMDocument $dom, \DOMXPath $xpath): void {
    $body = $xpath->query('//body')->item(0);
    foreach ($body->childNodes as $node) {
      if ($node instanceof \DOMElement) {
        if ($node->tagName === 'h1') {
          $body->removeChild($node);
        }
        break;
      }
    }
    if ($xpath->query('//h1')->length === 0) {
      return;
    }
    foreach (iterator_to_array($xpath->query('//h1|//h2|//h3|//h4|//h5|//h6')) as $heading) {
      $level = (int) substr($heading->tagName, 1);
      if ($level === 6) {
        continue;
      }
      $new = $dom->createElement('h' . ($level + 1));
      foreach (iterator_to_array($heading->attributes) as $attribute) {
        $new->setAttribute($attribute->name, $attribute->value);
      }
      while ($heading->firstChild) {
        $new->appendChild($heading->firstChild);
      }
      $heading->parentNode->replaceChild($new, $heading);
    }
  }

  /**
   * Wraps code samples written with single backticks in a pre element.
   *
   * The docs use inline code as a block in two ways: alone in a paragraph, or
   * alone in a cell of a one-column table. Code within a sentence, a list item
   * or a wider table stays inline. Paragraphs that follow each other are lines
   * of one sample, so they share one block.
   */
  protected function wrapCodeBlocks(\DOMDocument $dom, \DOMXPath $xpath): void {
    $only_code = 'count(*) = 1 and code and not(text()[normalize-space() != ""])';
    foreach (iterator_to_array($xpath->query("//td[count(../*) = 1][$only_code]")) as $cell) {
      $code = $xpath->query('code', $cell)->item(0);
      $pre = $dom->createElement('pre');
      $cell->replaceChild($pre, $code);
      $pre->appendChild($code);
    }

    $previous = NULL;
    // The first paragraph of a list item is the item's own text.
    foreach (iterator_to_array($xpath->query("//p[$only_code][not(parent::li) or preceding-sibling::*]")) as $paragraph) {
      $code = $xpath->query('code', $paragraph)->item(0);
      if ($previous && $xpath->query('preceding-sibling::*[1]', $paragraph)->item(0)?->isSameNode($previous)) {
        $previous->firstChild->appendChild($dom->createTextNode("\n" . $code->textContent));
        $paragraph->parentNode->removeChild($paragraph);
        continue;
      }
      $previous = $dom->createElement('pre');
      $paragraph->parentNode->replaceChild($previous, $paragraph);
      $previous->appendChild($code);
    }
  }

  /**
   * Slugifies heading text like python-markdown's toc extension.
   */
  protected function slugify(string $text): string {
    if (class_exists(\Normalizer::class)) {
      $text = \Normalizer::normalize($text, \Normalizer::FORM_KD) ?: $text;
    }
    $text = preg_replace('/[^\x00-\x7F]/', '', $text);
    $text = strtolower(trim(preg_replace('/[^\w\s-]/', '', $text)));
    return preg_replace('/[-\s]+/', '-', $text);
  }

  /**
   * Resolves a link target to a replacement href, or NULL if unusable.
   */
  protected function resolveLink(string $href, string $sourcePath, array $linkMap, array $ids): ?string {
    if ($href === '' || $href === '#') {
      return NULL;
    }
    if (str_starts_with($href, '#')) {
      return isset($ids[rawurldecode(substr($href, 1))]) ? $href : NULL;
    }
    if (preg_match('/^(https?|mailto):/i', $href)) {
      return $href;
    }
    $fragment = '';
    if (($pos = strpos($href, '#')) !== FALSE) {
      $fragment = substr($href, $pos);
    }
    $path = $this->resolveLocal($href, $sourcePath);
    if ($path === NULL || !isset($linkMap[$path])) {
      return NULL;
    }
    return $linkMap[$path] . ($fragment === '#' ? '' : $fragment);
  }

  /**
   * Resolves a local URL to a docs-relative path.
   *
   * @return string|null
   *   The normalized path, or NULL for remote, protocol-relative, empty, or
   *   escaping targets.
   */
  protected function resolveLocal(string $url, string $sourcePath): ?string {
    if ($url === '' || str_starts_with($url, '//') || preg_match('/^[a-z][a-z0-9+.-]*:/i', $url)) {
      return NULL;
    }
    $path = preg_split('/[?#]/', $url, 2)[0];
    $path = rawurldecode($path);
    if ($path === '' || str_contains($path, "\0") || str_contains($path, '\\')) {
      return NULL;
    }
    $segments = str_starts_with($path, '/') ? [] : array_slice(explode('/', $sourcePath), 0, -1);
    foreach (explode('/', $path) as $segment) {
      if ($segment === '' || $segment === '.') {
        continue;
      }
      if ($segment === '..') {
        if ($segments === []) {
          return NULL;
        }
        array_pop($segments);
        continue;
      }
      $segments[] = $segment;
    }
    return $segments === [] ? NULL : implode('/', $segments);
  }

}
