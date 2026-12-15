<?php

declare(strict_types=1);

namespace Drupal\access_documentation\Nav;

use Drupal\access_documentation\DocsImportException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Flattens the `nav` of an mkdocs.yml into parent/child NavItem records.
 */
class NavParser {

  /**
   * The root page key.
   */
  protected const ROOT = 'index.md';

  /**
   * Parses mkdocs.yml contents.
   *
   * @param string $yaml
   *   The mkdocs.yml contents.
   *
   * @return \Drupal\access_documentation\Nav\NavItem[]
   *   Items keyed by key, in document order, parents before children.
   *
   * @throws \Drupal\access_documentation\DocsImportException
   *   When the YAML or the nav structure is invalid.
   */
  public function parse(string $yaml): array {
    try {
      // Only `nav` is read, so tags used elsewhere in Material configs are
      // tolerated: Symfony rejects !!python/... tags outright, so drop those,
      // and let single-bang custom tags (!ENV) parse as tagged values.
      $data = Yaml::parse(preg_replace('/!!python\/[^\s,\]}]*/', '', $yaml), Yaml::PARSE_CUSTOM_TAGS);
    }
    catch (ParseException $e) {
      throw new DocsImportException('mkdocs.yml is not valid YAML: ' . $e->getMessage(), 0, $e);
    }
    if (!is_array($data) || !isset($data['nav']) || !is_array($data['nav']) || !array_is_list($data['nav'])) {
      throw new DocsImportException('mkdocs.yml has no nav list.');
    }

    $items = [];
    $root = NULL;
    $others = [];
    foreach ($data['nav'] as $entry) {
      [$title, $value] = $this->splitEntry($entry);
      if (is_string($value) && $this->isExternal($value)) {
        continue;
      }
      if (is_string($value) && $this->validatePath($value) === self::ROOT && $root === NULL) {
        $root = new NavItem(self::ROOT, self::ROOT, $title, NULL, 0);
        continue;
      }
      $others[] = [$title, $value];
    }
    if ($root === NULL) {
      throw new DocsImportException('The nav has no top-level index.md entry.');
    }
    $items[self::ROOT] = $root;

    $this->addChildren($items, $others, self::ROOT, []);
    return $items;
  }

  /**
   * Adds the entries of one nav level under a parent.
   *
   * @param \Drupal\access_documentation\Nav\NavItem[] $items
   *   The result so far, by reference.
   * @param array $entries
   *   List of [title, value] pairs for this level.
   * @param string $parentKey
   *   Key of the parent item.
   * @param string[] $slugs
   *   Slugs of the section titles above this level.
   */
  protected function addChildren(array &$items, array $entries, string $parentKey, array $slugs): void {
    $weight = 0;
    foreach ($entries as [$title, $value]) {
      if (is_string($value)) {
        $this->add($items, new NavItem($this->validatePath($value), $value, $title, $parentKey, $weight++));
        continue;
      }

      $children = [];
      foreach ($value as $child) {
        [$childTitle, $childValue] = $this->splitEntry($child);
        if (is_string($childValue) && $this->isExternal($childValue)) {
          continue;
        }
        $children[] = [$childTitle, $childValue];
      }

      $sectionSlugs = array_merge($slugs, [$this->slug($title ?? '')]);
      $indexAt = NULL;
      foreach ($children as $i => [$childTitle, $childValue]) {
        if ($childTitle === NULL && is_string($childValue) && basename($childValue) === 'index.md') {
          $indexAt = $i;
          break;
        }
      }

      if ($indexAt !== NULL) {
        // The index page stands for the section, so it takes no weight slot.
        $path = $this->validatePath($children[$indexAt][1]);
        $this->add($items, new NavItem($path, $path, $title, $parentKey, $weight++));
        unset($children[$indexAt]);
        $sectionKey = $path;
      }
      else {
        $sectionKey = 'section:' . implode('/', $sectionSlugs);
        $this->add($items, new NavItem($sectionKey, NULL, $title, $parentKey, $weight++));
      }
      $this->addChildren($items, array_values($children), $sectionKey, $sectionSlugs);
    }
  }

  /**
   * Splits a nav entry into its title and value.
   *
   * @return array
   *   A [title, value] pair; value is a path string or a list of entries.
   */
  protected function splitEntry(mixed $entry): array {
    if (is_string($entry)) {
      return [NULL, $entry];
    }
    if (!is_array($entry) || count($entry) !== 1) {
      throw new DocsImportException('A nav entry must be a path or a single "Title: value" pair.');
    }
    $title = array_key_first($entry);
    $value = $entry[$title];
    if (!is_string($value) && !(is_array($value) && array_is_list($value))) {
      throw new DocsImportException(sprintf('Nav entry "%s" must be a path or a list.', $title));
    }
    return [trim((string) $title), $value];
  }

  /**
   * Adds an item, refusing duplicate keys.
   */
  protected function add(array &$items, NavItem $item): void {
    if (isset($items[$item->key])) {
      throw new DocsImportException(sprintf('Duplicate nav entry "%s".', $item->key));
    }
    $items[$item->key] = $item;
  }

  /**
   * Checks a nav path is a safe relative .md path.
   *
   * @return string
   *   The path.
   */
  protected function validatePath(string $path): string {
    if ($path === '' || str_starts_with($path, '/') || str_contains($path, '\\') || str_contains($path, "\0")
      || !str_ends_with($path, '.md') || in_array('..', explode('/', $path), TRUE)) {
      throw new DocsImportException(sprintf('Invalid nav path "%s".', str_replace("\0", '', $path)));
    }
    return $path;
  }

  /**
   * Whether a nav value is an external URL.
   */
  protected function isExternal(string $value): bool {
    return (bool) preg_match('#^[a-z][a-z0-9+.-]*://#i', $value);
  }

  /**
   * Makes a key-safe slug from a section title.
   */
  protected function slug(string $title): string {
    return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-');
  }

}
