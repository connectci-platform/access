<?php

namespace Drupal\access_documentation;

use Drupal\access_documentation\Nav\NavParser;
use Drupal\access_documentation\Render\MarkdownRenderer;
use Drupal\access_documentation\Source\DocsSourceInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Transliteration\TransliterationInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Menu\MenuLinkManagerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\node\NodeInterface;
use Psr\Log\LoggerInterface;

/**
 * Imports an MkDocs repository into documentation_page nodes.
 *
 * Everything is fetched, parsed and rendered before the first write, so a
 * failed fetch changes nothing. The node writes share one transaction.
 */
class DocumentationImporter {

  const BUNDLE = 'documentation_page';
  const ROOT_ALIAS = '/documentation';
  const STATE_KEY = 'access_documentation.last_import';
  const LOCK_NAME = 'access_documentation_import';
  const DOMAIN = 'amp_cyberinfrastructure_org';
  const MAX_IMAGE_BYTES = 10485760;
  const IMAGE_TYPES = [
    'image/png' => 'png',
    'image/jpeg' => 'jpg',
    'image/gif' => 'gif',
    'image/webp' => 'webp',
  ];

  /**
   * Top-level slug that belongs to the separate /documentation/resources.
   */
  const RESERVED_SLUG = 'resources';

  /**
   * Constructs a DocumentationImporter.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected Connection $database,
    protected LockBackendInterface $lock,
    protected StateInterface $state,
    protected FileSystemInterface $fileSystem,
    protected FileUrlGeneratorInterface $fileUrlGenerator,
    protected TransliterationInterface $transliteration,
    protected LoggerInterface $logger,
    protected NavParser $navParser,
    protected MarkdownRenderer $renderer,
    protected TimeInterface $time,
    protected MenuLinkManagerInterface $menuLinkManager,
  ) {}

  /**
   * Imports the documentation from a source.
   *
   * @param \Drupal\access_documentation\Source\DocsSourceInterface $source
   *   The source to read.
   * @param bool $force
   *   Import even when the revision was already imported, and re-save pages.
   *
   * @return \Drupal\access_documentation\ImportResult
   *   What happened.
   *
   * @throws \Drupal\access_documentation\DocsImportException
   *   When anything needed could not be fetched or understood. Nothing is
   *   written in that case.
   */
  public function import(DocsSourceInterface $source, bool $force = FALSE): ImportResult {
    if (!$this->lock->acquire(self::LOCK_NAME, 600)) {
      throw new DocsImportException('Another documentation import is running.');
    }
    try {
      return $this->doImport($source, $force);
    }
    finally {
      $this->lock->release(self::LOCK_NAME);
    }
  }

  /**
   * Runs an import while holding the lock.
   */
  protected function doImport(DocsSourceInterface $source, bool $force): ImportResult {
    $revision = $source->getRevision();
    $stamp = $revision . '|' . MarkdownRenderer::VERSION;
    if (!$force && $this->state->get(self::STATE_KEY) === $stamp) {
      return new ImportResult(skipped: TRUE);
    }

    $warnings = [];
    $items = $this->navParser->parse($source->getFile('mkdocs.yml', $revision));

    // Fetch everything first.
    $markdown = [];
    $titles = [];
    foreach ($items as $key => $item) {
      $titles[$key] = $item->title;
      if ($item->sourcePath === NULL) {
        continue;
      }
      $path = 'docs/' . $item->sourcePath;
      $markdown[$key] = $source->getFile($path, $revision);
      if (trim($markdown[$key]) === '') {
        throw new DocsImportException("Documentation page $path is empty.");
      }
      $titles[$key] ??= $this->renderer->getTitle($markdown[$key]);
      $titles[$key] ??= str_replace('_', ' ', pathinfo($item->sourcePath, PATHINFO_FILENAME));
    }
    foreach ($items as $key => $item) {
      $titles[$key] = mb_substr(trim((string) ($titles[$key] ?? '')), 0, 255) ?: 'Untitled';
    }
    $images = $this->fetchImages($source, $revision, $items, $markdown, $warnings);

    // Plan: existing nodes, aliases, rendered HTML.
    $existing = $this->loadExisting();
    $aliases = $this->planAliases($items, $titles, $existing, $warnings);
    $linkMap = [];
    foreach ($items as $key => $item) {
      if ($item->sourcePath !== NULL) {
        $linkMap[$item->sourcePath] = $aliases[$key];
      }
    }
    $imageMap = [];
    foreach ($images as $relative => $image) {
      $imageMap[$relative] = $this->fileUrlGenerator->generateString($image['uri']);
    }
    $html = [];
    foreach ($items as $key => $item) {
      $html[$key] = '';
      if ($item->sourcePath !== NULL) {
        $page = $this->renderer->render($markdown[$key], $item->sourcePath, $linkMap, $imageMap);
        $html[$key] = $page->html;
        array_push($warnings, ...$page->warnings);
      }
    }

    // Writes start here.
    $this->writeImages($images);
    $counts = $this->writeNodes($items, $titles, $html, $aliases, $existing, $revision, $force);

    // Outside the transaction, and before the revision is recorded: if this
    // throws, the next run is not skipped and retries.
    $this->menuLinkManager->rebuild();
    $this->state->set(self::STATE_KEY, $stamp);
    $warnings = array_values(array_unique($warnings));
    $result = new ImportResult($counts['created'], $counts['updated'], $counts['unchanged'], $counts['unpublished'], FALSE, $warnings);
    $this->logger->info('Documentation import of @revision: @created created, @updated updated, @unchanged unchanged, @unpublished unpublished, @warnings warnings.', [
      '@revision' => $revision,
      '@created' => $result->created,
      '@updated' => $result->updated,
      '@unchanged' => $result->unchanged,
      '@unpublished' => $result->unpublished,
      '@warnings' => count($warnings),
    ]);
    foreach ($warnings as $warning) {
      $this->logger->warning('@warning', ['@warning' => $warning]);
    }
    return $result;
  }

  /**
   * Fetches and validates the images the pages reference.
   *
   * @param \Drupal\access_documentation\Source\DocsSourceInterface $source
   *   The source.
   * @param string $revision
   *   The revision being imported.
   * @param \Drupal\access_documentation\Nav\NavItem[] $items
   *   Nav items keyed by key.
   * @param string[] $markdown
   *   Page markdown keyed by item key.
   * @param string[] $warnings
   *   Collects warnings.
   *
   * @return array<string, array{uri: string, data: string}>
   *   Images keyed by docs-relative path.
   */
  protected function fetchImages(DocsSourceInterface $source, string $revision, array $items, array $markdown, array &$warnings): array {
    $images = [];
    $seen = [];
    foreach ($items as $key => $item) {
      if (!isset($markdown[$key])) {
        continue;
      }
      foreach ($this->renderer->getImages($markdown[$key], $item->sourcePath) as $relative) {
        if (isset($seen[$relative])) {
          continue;
        }
        $seen[$relative] = TRUE;
        try {
          $data = $source->getFile('docs/' . $relative, $revision);
        }
        catch (DocsImportException $e) {
          // Only a file that is not there is tolerable. Any other failure may
          // be temporary, and recording this revision as imported would leave
          // the page without its image until the next push.
          if ($e->getCode() !== DocsImportException::NOT_FOUND) {
            throw $e;
          }
          $warnings[] = "Missing image docs/$relative: " . $e->getMessage();
          continue;
        }
        $info = strlen($data) <= self::MAX_IMAGE_BYTES ? @getimagesizefromstring($data) : FALSE;
        $extension = $info ? (self::IMAGE_TYPES[$info['mime']] ?? NULL) : NULL;
        if ($extension === NULL) {
          $warnings[] = "Skipped image docs/$relative: not a PNG, JPEG, GIF or WebP image under 10 MB.";
          continue;
        }
        $name = trim(preg_replace('/[^A-Za-z0-9_-]+/', '-', pathinfo($relative, PATHINFO_FILENAME)), '-');
        $name = substr($name !== '' ? $name : 'image', 0, 100);
        $images[$relative] = [
          'uri' => 'public://documentation/' . substr(hash('sha256', $data), 0, 16) . "-$name.$extension",
          'data' => $data,
        ];
      }
    }
    return $images;
  }

  /**
   * Saves images that are not on disk yet.
   *
   * @param array<string, array{uri: string, data: string}> $images
   *   Images from fetchImages().
   */
  protected function writeImages(array $images): void {
    if (!$images) {
      return;
    }
    $directory = 'public://documentation';
    if (!$this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY)) {
      throw new DocsImportException('The documentation image directory is not writable.');
    }
    foreach ($images as $image) {
      if (!file_exists($image['uri'])) {
        // Throws a FileWriteException on failure.
        $this->fileSystem->saveData($image['data'], $image['uri'], FileExists::Replace);
      }
    }
  }

  /**
   * Loads every documentation node.
   *
   * @return \Drupal\node\NodeInterface[]
   *   All nodes keyed by nid.
   */
  protected function loadExisting(): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('type', self::BUNDLE)->sort('nid')->execute();
    return $storage->loadMultiple($ids);
  }

  /**
   * Finds the node for each nav key, first one wins.
   *
   * @param \Drupal\node\NodeInterface[] $existing
   *   Nodes from loadExisting().
   *
   * @return \Drupal\node\NodeInterface[]
   *   Nodes keyed by field_doc_source.
   */
  protected function indexBySource(array $existing): array {
    $bySource = [];
    foreach ($existing as $node) {
      $source = (string) $node->get('field_doc_source')->value;
      if ($source !== '') {
        $bySource[$source] ??= $node;
      }
    }
    return $bySource;
  }

  /**
   * Chooses an alias for every item.
   *
   * @param \Drupal\access_documentation\Nav\NavItem[] $items
   *   Nav items, parents first.
   * @param string[] $titles
   *   Titles keyed by item key.
   * @param \Drupal\node\NodeInterface[] $existing
   *   Existing nodes.
   * @param string[] $warnings
   *   Collects warnings.
   *
   * @return string[]
   *   Aliases keyed by item key.
   */
  protected function planAliases(array $items, array $titles, array $existing, array &$warnings): array {
    // Aliases of documentation pages are all reassigned by this import, so
    // only aliases of other content count as taken.
    $ownPaths = array_values(array_map(fn(NodeInterface $node) => '/node/' . $node->id(), $existing));
    $aliases = [];
    $used = [];
    foreach ($items as $key => $item) {
      if ($item->parentKey === NULL) {
        // The landing page always takes the section URL.
        if ($this->aliasTakenElsewhere(self::ROOT_ALIAS, $ownPaths)) {
          $warnings[] = 'Another node already uses ' . self::ROOT_ALIAS . '; the documentation landing page uses it too.';
        }
        $aliases[$key] = self::ROOT_ALIAS;
        $used[self::ROOT_ALIAS] = TRUE;
        continue;
      }
      $parentAlias = $aliases[$item->parentKey];
      $slug = $this->slugify($titles[$key]);
      for ($n = 1;; $n++) {
        $suffix = $n > 1 ? "-$n" : '';
        $segment = rtrim(substr($slug, 0, 100 - strlen($suffix)), '-') . $suffix;
        $candidate = "$parentAlias/$segment";
        if (isset($used[$candidate])) {
          continue;
        }
        $reserved = $parentAlias === self::ROOT_ALIAS && $segment === self::RESERVED_SLUG;
        if ($reserved || $this->aliasTakenElsewhere($candidate, $ownPaths)) {
          $warnings[] = "Alias $candidate is already in use elsewhere, so the page \"{$titles[$key]}\" needs another.";
          continue;
        }
        break;
      }
      // Only a taken alias warns; sibling collisions are expected.
      $aliases[$key] = $candidate;
      $used[$candidate] = TRUE;
    }
    return $aliases;
  }

  /**
   * Checks whether an alias belongs to something other than our own pages.
   *
   * @param string $alias
   *   The alias.
   * @param string[] $ownPaths
   *   System paths of the existing documentation pages.
   */
  protected function aliasTakenElsewhere(string $alias, array $ownPaths): bool {
    $query = $this->entityTypeManager->getStorage('path_alias')->getQuery()
      ->accessCheck(FALSE)
      ->condition('alias', $alias);
    if ($ownPaths) {
      $query->condition('path', $ownPaths, 'NOT IN');
    }
    return (bool) $query->range(0, 1)->execute();
  }

  /**
   * Turns a title into a URL segment of at most 100 characters.
   */
  protected function slugify(string $title): string {
    $slug = strtolower($this->transliteration->transliterate($title, 'en'));
    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', $slug), '-');
    $slug = rtrim(substr($slug, 0, 100), '-');
    return $slug !== '' ? $slug : 'page';
  }

  /**
   * Creates, updates and unpublishes nodes in one transaction.
   *
   * @param \Drupal\access_documentation\Nav\NavItem[] $items
   *   Nav items keyed by key, parents first.
   * @param string[] $titles
   *   Titles keyed by item key.
   * @param string[] $html
   *   Rendered HTML keyed by item key.
   * @param string[] $aliases
   *   Aliases keyed by item key.
   * @param \Drupal\node\NodeInterface[] $existing
   *   Existing nodes from loadExisting().
   * @param string $revision
   *   The revision being imported.
   * @param bool $force
   *   Re-save unchanged pages.
   *
   * @return int[]
   *   Counts keyed created, updated, unchanged, unpublished.
   */
  protected function writeNodes(array $items, array $titles, array $html, array $aliases, array $existing, string $revision, bool $force): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'unpublished' => 0];
    $log = "Imported from documentation revision $revision.";
    $transaction = $this->database->startTransaction();
    try {
      $nodes = $this->indexBySource($existing);
      $saved = [];

      // Removed pages go first and give up their alias, so a page whose source
      // file was moved can take over the URL.
      $kept = [];
      foreach (array_intersect_key($nodes, $items) as $node) {
        $kept[$node->id()] = TRUE;
      }
      foreach ($existing as $node) {
        if (!isset($kept[$node->id()]) && $node->isPublished()) {
          $node->setUnpublished();
          $node->get('path')->alias = '';
          $node->get('path')->pathauto = 0;
          $node->setNewRevision(TRUE);
          $node->setRevisionLogMessage("Unpublished: no longer in the documentation navigation ($revision).");
          $this->saveNode($node);
          $counts['unpublished']++;
        }
      }

      foreach ($items as $key => $item) {
        $hash = hash('sha256', json_encode([
          $titles[$key], $html[$key], $item->parentKey, $item->weight, $aliases[$key], MarkdownRenderer::VERSION,
        ]));
        $node = $nodes[$key] ?? NULL;
        if ($node) {
          if (!$force && $node->isPublished() && $node->get('field_doc_hash')->value === $hash) {
            $saved[$key] = $node;
            $counts['unchanged']++;
            continue;
          }
        }
        else {
          $node = $storage->create(['type' => self::BUNDLE, 'uid' => 1]);
        }
        $isNew = $node->isNew();
        $node->setTitle($titles[$key]);
        $node->set('body', ['value' => $html[$key], 'format' => 'documentation']);
        // Pathauto would otherwise regenerate (and drop) the alias.
        // Set per property so an existing alias entity is updated, not
        // duplicated.
        $node->get('path')->alias = $aliases[$key];
        $node->get('path')->pathauto = 0;
        $node->set('field_domain_access', [['target_id' => self::DOMAIN]]);
        $node->set('field_domain_all_affiliates', 0);
        $node->set('field_doc_source', $key);
        $node->set('field_doc_hash', $hash);
        $node->set('field_doc_weight', $item->weight);
        $node->set('field_doc_parent', $item->parentKey === NULL ? NULL : ['target_id' => $saved[$item->parentKey]->id()]);
        $node->setPublished();
        $node->setNewRevision(TRUE);
        $node->setRevisionLogMessage($log);
        $node->setRevisionCreationTime($this->time->getRequestTime());
        $this->saveNode($node);
        $saved[$key] = $node;
        $counts[$isNew ? 'created' : 'updated']++;
      }
      $this->deleteShadowingRedirects($aliases);
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      // Entities loaded during the failed run no longer match the database.
      $storage->resetCache();
      throw $e;
    }
    return $counts;
  }

  /**
   * Deletes redirects that start at the URL of a current page.
   *
   * Redirect adds one whenever an alias changes. When another page takes over
   * the old URL in the same import, that redirect would win over the page.
   *
   * @param string[] $aliases
   *   The aliases now in use.
   */
  protected function deleteShadowingRedirects(array $aliases): void {
    if (!$this->entityTypeManager->hasDefinition('redirect')) {
      return;
    }
    $storage = $this->entityTypeManager->getStorage('redirect');
    $paths = array_map(fn(string $alias) => ltrim($alias, '/'), array_values($aliases));
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('redirect_source.path', $paths, 'IN')
      ->execute();
    $storage->delete($storage->loadMultiple($ids));
  }

  /**
   * Saves a node. A seam for tests.
   */
  protected function saveNode(NodeInterface $node): void {
    $node->save();
  }

}
