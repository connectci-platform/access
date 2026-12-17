<?php

namespace Drupal\Tests\access_documentation\Kernel;

use Drupal\access_documentation\DocsImportException;
use Drupal\access_documentation\DocumentationImporter;
use Drupal\access_documentation\Source\LocalDocsSource;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;

/**
 * Tests importing documentation into nodes.
 *
 * @group access_documentation
 */
class DocumentationImporterTest extends DocumentationImportTestBase {

  /**
   * Builds the hierarchy, order and aliases from the nav.
   */
  public function testHierarchyOrderAndAliases(): void {
    $result = $this->importer->import($this->fixture());
    $this->assertSame(7, $result->created);
    $this->assertFalse($result->skipped);

    $expected = [
      'index.md' => ['/documentation', NULL, 0],
      'getting-started/index.md' => ['/documentation/getting-started', 'index.md', 0],
      'getting-started/install.md' => ['/documentation/getting-started/install-guide', 'getting-started/index.md', 0],
      'getting-started/config.md' => ['/documentation/getting-started/config', 'getting-started/index.md', 1],
      'section:reference' => ['/documentation/reference', 'index.md', 1],
      'glossary.md' => ['/documentation/reference/glossary', 'section:reference', 0],
      'faq.md' => ['/documentation/faq', 'index.md', 2],
    ];
    foreach ($expected as $key => [$alias, $parent, $weight]) {
      $node = $this->nodeFor($key);
      $this->assertNotNull($node, $key);
      $this->assertSame($alias, $this->aliasOf($node), "alias of $key");
      $this->assertSame($weight, (int) $node->get('field_doc_weight')->value, "weight of $key");
      $this->assertSame($parent === NULL ? NULL : (int) $this->nodeFor($parent)->id(), $node->get('field_doc_parent')->target_id === NULL ? NULL : (int) $node->get('field_doc_parent')->target_id, "parent of $key");
      $this->assertTrue($node->isPublished());
      // Generated sections have an empty body, which stores no format.
      if ($key !== 'section:reference') {
        $this->assertSame('documentation', $node->get('body')->format);
      }
      $this->assertSame(DocumentationImporter::DOMAIN, $node->get('field_domain_access')->target_id);
      $this->assertSame(0, (int) $node->get('field_domain_all_affiliates')->value);
      $this->assertSame(1, (int) $node->getOwnerId());
    }
  }

  /**
   * A section's index page becomes the section landing page.
   */
  public function testSectionIndexIsLandingPage(): void {
    $this->importer->import($this->fixture());
    $landing = $this->nodeFor('getting-started/index.md');
    $this->assertSame('Getting Started', $landing->label());
    $this->assertStringContainsString('Begin.', $landing->get('body')->value);
    $this->assertNull($this->nodeFor('section:getting-started'));
  }

  /**
   * A section without a page is generated with an empty body.
   */
  public function testGeneratedSection(): void {
    $this->importer->import($this->fixture());
    $section = $this->nodeFor('section:reference');
    $this->assertSame('Reference', $section->label());
    $this->assertSame('', (string) $section->get('body')->value);
  }

  /**
   * Relative markdown links point at the target page's alias.
   */
  public function testRelativeLinkRewritten(): void {
    $this->importer->import($this->fixture());
    $body = $this->nodeFor('getting-started/install.md')->get('body')->value;
    $this->assertStringContainsString('href="/documentation/getting-started/config"', $body);
  }

  /**
   * Changing one file saves only that page.
   */
  public function testSecondRunUpdatesOnlyChangedPage(): void {
    $source = $this->fixture();
    $this->importer->import($source);
    $nid = $this->nodeFor('getting-started/config.md')->id();
    $source->files['docs/getting-started/config.md'] = "# Config\n\nNew settings.\n";
    $result = $this->importer->import($source);
    $this->assertSame([0, 1, 6, 0], [$result->created, $result->updated, $result->unchanged, $result->unpublished]);
    $node = $this->nodeFor('getting-started/config.md');
    $this->assertSame($nid, $node->id());
    $this->assertStringContainsString('New settings.', $node->get('body')->value);
    $this->assertSame('/documentation/getting-started/config', $this->aliasOf($node));
  }

  /**
   * The same revision is skipped unless forced.
   */
  public function testUnchangedRevisionSkipped(): void {
    $source = $this->fixture();
    $this->importer->import($source);
    $this->assertTrue($this->importer->import($source)->skipped);
    $forced = $this->importer->import($source, TRUE);
    $this->assertFalse($forced->skipped);
    $this->assertSame(7, $forced->updated);
    $this->assertSame('/documentation/getting-started/install-guide', $this->aliasOf($this->nodeFor('getting-started/install.md')));
  }

  /**
   * A page that leaves the nav is unpublished and returns as the same node.
   */
  public function testRemovedPageUnpublishedAndRestored(): void {
    $source = $this->fixture();
    $this->importer->import($source);
    $nid = $this->nodeFor('faq.md')->id();
    $original = $source->files['mkdocs.yml'];
    $source->files['mkdocs.yml'] = str_replace("\n  - FAQ: faq.md", '', $original);
    $result = $this->importer->import($source);
    $this->assertSame(1, $result->unpublished);
    $this->assertFalse($this->nodeFor('faq.md')->isPublished());
    $this->assertSame(7, $this->countNodes());

    $source->files['mkdocs.yml'] = $original;
    $result = $this->importer->import($source);
    $this->assertSame(1, $result->updated);
    $node = $this->nodeFor('faq.md');
    $this->assertSame($nid, $node->id());
    $this->assertTrue($node->isPublished());
    $this->assertSame(7, $this->countNodes());
  }

  /**
   * A retitled page keeps its node, moves its alias and redirects the old one.
   */
  public function testRetitledPageKeepsNodeAndRedirects(): void {
    $source = $this->fixture();
    $this->importer->import($source);
    $nid = $this->nodeFor('getting-started/config.md')->id();
    $source->files['mkdocs.yml'] = str_replace('Config: getting-started', 'Settings: getting-started', $source->files['mkdocs.yml']);
    $this->importer->import($source);
    $node = $this->nodeFor('getting-started/config.md');
    $this->assertSame($nid, $node->id());
    $this->assertSame('Settings', $node->label());
    $this->assertSame('/documentation/getting-started/settings', $this->aliasOf($node));
    $redirects = $this->container->get('redirect.repository')->findBySourcePath('documentation/getting-started/config');
    $this->assertCount(1, $redirects);
  }

  /**
   * A failed fetch changes nothing, even from the last page.
   */
  public function testFailedFetchChangesNothing(): void {
    $source = $this->fixture();
    $source->failing = ['docs/faq.md'];
    try {
      $this->importer->import($source);
      $this->fail('Expected an exception.');
    }
    catch (DocsImportException) {
    }
    $this->assertSame(0, $this->countNodes());

    // After a good import, a later failure leaves the content as it was.
    $source->failing = [];
    $this->importer->import($source);
    $hash = $this->nodeFor('getting-started/config.md')->get('field_doc_hash')->value;
    $source->files['docs/getting-started/config.md'] = "# Config\n\nChanged.\n";
    $source->failing = ['docs/faq.md'];
    try {
      $this->importer->import($source);
      $this->fail('Expected an exception.');
    }
    catch (DocsImportException) {
    }
    \Drupal::entityTypeManager()->getStorage('node')->resetCache();
    $this->assertSame($hash, $this->nodeFor('getting-started/config.md')->get('field_doc_hash')->value);
  }

  /**
   * A blank page is an error that names the path.
   */
  public function testBlankPageThrows(): void {
    $source = $this->fixture();
    $source->files['docs/glossary.md'] = "  \n";
    $this->expectException(DocsImportException::class);
    $this->expectExceptionMessage('docs/glossary.md');
    $this->importer->import($source);
  }

  /**
   * An exception while writing rolls everything back.
   */
  public function testWriteFailureRollsBack(): void {
    $failing = new class(
      $this->container->get('entity_type.manager'),
      $this->container->get('database'),
      $this->container->get('lock'),
      $this->container->get('state'),
      $this->container->get('file_system'),
      $this->container->get('file_url_generator'),
      $this->container->get('transliteration'),
      $this->container->get('logger.channel.access_documentation'),
      $this->container->get('access_documentation.nav_parser'),
      $this->container->get('access_documentation.markdown_renderer'),
      $this->container->get('datetime.time'),
      $this->container->get('plugin.manager.menu.link'),
    ) extends DocumentationImporter {

      /**
       * Saves performed so far.
       */
      public int $saves = 0;

      /**
       * {@inheritdoc}
       */
      protected function saveNode(NodeInterface $node): void {
        if (++$this->saves === 4) {
          throw new \RuntimeException('Disk full');
        }
        parent::saveNode($node);
      }

    };
    $source = $this->fixture();
    try {
      $failing->import($source);
      $this->fail('Expected an exception.');
    }
    catch (\RuntimeException $e) {
      $this->assertSame('Disk full', $e->getMessage());
    }
    $this->assertSame(0, $this->countNodes());
    $this->assertCount(0, \Drupal::entityTypeManager()->getStorage('path_alias')->loadMultiple());
    // The failed run is not recorded, so a retry imports.
    $this->assertSame(7, $this->importer->import($source)->created);
  }

  /**
   * An alias used by an unrelated node pushes the page to -2 with a warning.
   */
  public function testAliasCollisionWithUnrelatedNode(): void {
    $other = Node::create([
      'type' => 'page',
      'title' => 'Unrelated',
      'status' => 1,
      'path' => ['alias' => '/documentation/faq', 'pathauto' => 0],
    ]);
    $other->save();
    $result = $this->importer->import($this->fixture());
    $this->assertSame('/documentation/faq-2', $this->aliasOf($this->nodeFor('faq.md')));
    $this->assertSame('/documentation/faq', $this->aliasOf($other));
    $this->assertNotEmpty(array_filter($result->warnings, fn ($w) => str_contains($w, '/documentation/faq')));

    // The page keeps its alias on the next run.
    $this->importer->import($this->fixture(), TRUE);
    $this->assertSame('/documentation/faq-2', $this->aliasOf($this->nodeFor('faq.md')));
  }

  /**
   * Sibling pages with the same title get numbered aliases.
   */
  public function testSiblingCollision(): void {
    $source = $this->fixture();
    $source->files['mkdocs.yml'] .= "\n  - Faq: faq2.md\n";
    $source->files['docs/faq2.md'] = "# Other\n\nMore.\n";
    $result = $this->importer->import($source);
    $this->assertSame('/documentation/faq', $this->aliasOf($this->nodeFor('faq.md')));
    $this->assertSame('/documentation/faq-2', $this->aliasOf($this->nodeFor('faq2.md')));
    $this->assertSame([], $result->warnings);
  }

  /**
   * The top-level slug "resources" belongs to a separate section.
   */
  public function testReservedResourcesSlug(): void {
    $source = $this->fixture();
    $source->files['mkdocs.yml'] .= "\n  - Resources: resources.md\n";
    $source->files['docs/resources.md'] = "# Resources\n\nLinks.\n";
    $result = $this->importer->import($source);
    $this->assertSame('/documentation/resources-2', $this->aliasOf($this->nodeFor('resources.md')));
    $this->assertNotEmpty($result->warnings);
  }

  /**
   * A bad image is skipped with a warning; a good one is stored.
   */
  public function testBadImageSkipped(): void {
    $source = $this->fixture();
    $source->files['docs/faq.md'] = "# FAQ\n\n![Good](img/good.png)\n\n![Bad](img/bad.png)\n\n![Gone](img/gone.png)\n";
    $source->files['docs/img/good.png'] = base64_decode(self::PNG);
    $source->files['docs/img/bad.png'] = 'this is not an image';
    $result = $this->importer->import($source);

    $hash = substr(hash('sha256', base64_decode(self::PNG)), 0, 16);
    $this->assertFileExists("public://documentation/$hash-good.png");
    $body = $this->nodeFor('faq.md')->get('body')->value;
    $this->assertStringContainsString("documentation/$hash-good.png", $body);
    $this->assertStringNotContainsString('bad.png', $body);
    $this->assertStringNotContainsString('img/gone', $body);
    $this->assertNotEmpty(array_filter($result->warnings, fn ($w) => str_contains($w, 'bad.png')));
    $this->assertNotEmpty(array_filter($result->warnings, fn ($w) => str_contains($w, 'gone.png')));
  }

  /**
   * A temporary image failure stops the import, so the next run retries it.
   */
  public function testImageFetchFailureStopsImport(): void {
    $source = $this->fixture();
    $source->files['docs/faq.md'] = "# FAQ\n\n![Good](img/good.png)\n";
    $source->files['docs/img/good.png'] = base64_decode(self::PNG);
    $source->failing = ['docs/img/good.png'];
    try {
      $this->importer->import($source);
      $this->fail('Expected an exception.');
    }
    catch (DocsImportException) {
    }
    $this->assertSame(0, $this->countNodes());
    $source->failing = [];
    $this->assertSame(7, $this->importer->import($source)->created);
  }

  /**
   * A page whose source file was moved keeps its URL.
   */
  public function testMovedFileKeepsAlias(): void {
    $source = $this->fixture();
    $this->importer->import($source);
    $source->files['mkdocs.yml'] = str_replace('FAQ: faq.md', 'FAQ: help/faq.md', $source->files['mkdocs.yml']);
    $source->files['docs/help/faq.md'] = $source->files['docs/faq.md'];
    unset($source->files['docs/faq.md']);
    $result = $this->importer->import($source);
    $this->assertSame([1, 1], [$result->created, $result->unpublished]);
    $this->assertSame([], $result->warnings);
    $this->assertSame('/documentation/faq', $this->aliasOf($this->nodeFor('help/faq.md')));
    $this->assertNull($this->aliasOf($this->nodeFor('faq.md')));
  }

  /**
   * Pages that swap titles swap URLs, with no redirect shadowing either one.
   */
  public function testSwappedTitlesLeaveNoShadowingRedirect(): void {
    $source = $this->fixture();
    $this->importer->import($source);
    $source->files['mkdocs.yml'] = strtr($source->files['mkdocs.yml'], [
      'Install Guide: ' => 'Config: ',
      'Config: ' => 'Install Guide: ',
    ]);
    $this->importer->import($source);
    $this->assertSame('/documentation/getting-started/config', $this->aliasOf($this->nodeFor('getting-started/install.md')));
    $this->assertSame('/documentation/getting-started/install-guide', $this->aliasOf($this->nodeFor('getting-started/config.md')));
    $repository = $this->container->get('redirect.repository');
    foreach (['config', 'install-guide'] as $slug) {
      $this->assertCount(0, $repository->findBySourcePath("documentation/getting-started/$slug"));
    }
  }

  /**
   * The local source reads only inside its directory.
   */
  public function testLocalSourceStaysInsideDirectory(): void {
    $base = sys_get_temp_dir() . '/' . uniqid('adocs', TRUE);
    mkdir("$base/repo/docs", 0777, TRUE);
    file_put_contents("$base/repo/mkdocs.yml", 'nav: []');
    file_put_contents("$base/secret.md", 'secret');
    symlink("$base/secret.md", "$base/repo/docs/link.md");
    $source = new LocalDocsSource("$base/repo");
    $this->assertSame('nav: []', $source->getFile('mkdocs.yml', ''));
    foreach (['../secret.md', 'docs/link.md', 'docs/none.md'] as $path) {
      try {
        $source->getFile($path, '');
        $this->fail("Expected an exception for $path.");
      }
      catch (DocsImportException $e) {
        $this->assertSame(DocsImportException::NOT_FOUND, $e->getCode());
      }
    }
  }

  /**
   * Child pages are listed in weight order and hide unpublished pages.
   */
  public function testChildrenList(): void {
    $this->enableChildrenDisplay();
    $this->importer->import($this->fixture());
    $renderer = $this->container->get('renderer');
    $view = fn (string $key) => $this->container->get('entity_type.manager')->getViewBuilder('node')->view($this->nodeFor($key), 'default');

    $build = $view('index.md');
    $html = (string) $renderer->renderRoot($build);
    $this->assertStringContainsString('documentation-children', $html);
    $positions = array_map(fn ($t) => strpos($html, ">$t</a>"), ['Getting Started', 'Reference', 'FAQ']);
    $this->assertNotContains(FALSE, $positions);
    $sorted = $positions;
    sort($sorted);
    $this->assertSame($sorted, $positions);
    $this->assertContains('node_list:documentation_page', $build['#cache']['tags']);

    $faq = $this->nodeFor('faq.md');
    $faq->setUnpublished()->save();
    $build = $view('index.md');
    $html = (string) $renderer->renderRoot($build);
    $this->assertStringNotContainsString('>FAQ</a>', $html);
    $this->assertStringContainsString('>Reference</a>', $html);

    // A page without children renders no list.
    $build = $view('glossary.md');
    $html = (string) $renderer->renderRoot($build);
    $this->assertStringNotContainsString('documentation-children', $html);
  }

}
