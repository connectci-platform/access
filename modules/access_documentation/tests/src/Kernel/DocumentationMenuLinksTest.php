<?php

namespace Drupal\Tests\access_documentation\Kernel;

use Drupal\access_documentation\DocumentationImporter;
use Drupal\access_documentation\Plugin\Derivative\DocumentationMenuLinks;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Menu\MenuLinkManagerInterface;
use Drupal\Core\Menu\MenuLinkTreeElement;
use Drupal\Core\Menu\MenuTreeParameters;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\system\Entity\Menu;

/**
 * Tests the menu links derived from imported documentation pages.
 *
 * @group access_documentation
 */
class DocumentationMenuLinksTest extends DocumentationImportTestBase {

  const MENU = 'access-documentation';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    Menu::create(['id' => self::MENU, 'label' => 'Documentation'])->save();
  }

  /**
   * Loads the menu as nested arrays: title => children, in tree order.
   *
   * @return array<string, mixed>
   *   The nested titles.
   */
  protected function tree(): array {
    $tree_service = \Drupal::menuTree();
    $tree = $tree_service->load(self::MENU, new MenuTreeParameters());
    $tree = $tree_service->transform($tree, [['callable' => 'menu.default_tree_manipulators:generateIndexAndSort']]);
    return $this->flatten($tree);
  }

  /**
   * Converts a menu tree to nested title arrays.
   *
   * @param \Drupal\Core\Menu\MenuLinkTreeElement[] $tree
   *   The tree.
   *
   * @return array<string, mixed>
   *   The nested titles.
   */
  protected function flatten(array $tree): array {
    $result = [];
    foreach ($tree as $element) {
      $this->assertInstanceOf(MenuLinkTreeElement::class, $element);
      $title = (string) $element->link->getTitle();
      $this->assertArrayNotHasKey($title, $result, "Duplicate link $title");
      $result[$title] = $this->flatten($element->subtree);
    }
    return $result;
  }

  /**
   * Counts the derived links in the menu.
   */
  protected function countLinks(): int {
    return count(\Drupal::service('plugin.manager.menu.link')->getDefinitions()) - $this->countOtherLinks();
  }

  /**
   * Counts menu links that are not derived from documentation pages.
   */
  protected function countOtherLinks(): int {
    $count = 0;
    foreach (\Drupal::service('plugin.manager.menu.link')->getDefinitions() as $id => $definition) {
      if (!str_starts_with($id, 'access_documentation.pages:')) {
        $count++;
      }
    }
    return $count;
  }

  /**
   * Builds a source from a nav and pages named after their files.
   *
   * @param string $nav
   *   The nav YAML, indented as under the nav key.
   * @param string[] $pages
   *   Page paths below docs/.
   */
  protected function source(string $nav, array $pages): ArrayDocsSource {
    $files = ['mkdocs.yml' => "site_name: Test\nnav:\n$nav\n"];
    foreach ($pages as $page) {
      $title = ucfirst(pathinfo($page, PATHINFO_FILENAME));
      $files["docs/$page"] = "# $title\n\nBody.\n";
    }
    return new ArrayDocsSource($files);
  }

  /**
   * Links nest and order as the nav does; the landing page has none.
   */
  public function testNestingAndOrder(): void {
    $this->importer->import($this->fixture());
    $this->assertSame([
      'Getting Started' => [
        'Install Guide' => [],
        'Config' => [],
      ],
      'Reference' => [
        'Glossary' => [],
      ],
      'FAQ' => [],
    ], $this->tree());
    // The landing page has no link, and no link points at it.
    $root = $this->nodeFor('index.md');
    $this->assertArrayNotHasKey('access_documentation.pages:' . $root->id(), \Drupal::service('plugin.manager.menu.link')->getDefinitions());
    $this->assertSame(6, $this->countLinks());
    // The base definition is not a link itself.
    $this->assertArrayNotHasKey('access_documentation.pages', \Drupal::service('plugin.manager.menu.link')->getDefinitions());
    // Children of the landing page are top-level links.
    foreach (['getting-started/index.md', 'section:reference', 'faq.md'] as $key) {
      $link = \Drupal::service('plugin.manager.menu.link')->getDefinition('access_documentation.pages:' . $this->nodeFor($key)->id());
      $this->assertEmpty($link['parent'], $key);
      $this->assertSame(self::MENU, $link['menu_name']);
      $this->assertSame('entity.node.canonical', $link['route_name']);
    }
    $link = \Drupal::service('plugin.manager.menu.link')->getDefinition('access_documentation.pages:' . $this->nodeFor('getting-started/config.md')->id());
    $this->assertSame('access_documentation.pages:' . $this->nodeFor('getting-started/index.md')->id(), $link['parent']);
    $this->assertSame(1, (int) $link['weight']);
  }

  /**
   * A deep nav gives a chain of parents.
   */
  public function testDeepNesting(): void {
    $nav = <<<'YAML'
  - Home: index.md
  - One:
    - one/index.md
    - Two:
      - two/index.md
      - Three:
        - three/index.md
        - Four:
          - four/index.md
          - Five: five.md
    - Sibling: sibling.md
YAML;
    $pages = [
      'index.md',
      'one/index.md',
      'two/index.md',
      'three/index.md',
      'four/index.md',
      'five.md',
      'sibling.md',
    ];
    $this->importer->import($this->source($nav, $pages));
    $this->assertSame([
      'One' => [
        'Two' => [
          'Three' => [
            'Four' => [
              'Five' => [],
            ],
          ],
        ],
        'Sibling' => [],
      ],
    ], $this->tree());
    // Parents along the chain, from the stored definitions.
    $definitions = \Drupal::service('plugin.manager.menu.link')->getDefinitions();
    $chain = [];
    foreach ($definitions as $id => $definition) {
      if (str_starts_with($id, 'access_documentation.pages:')) {
        $chain[$definition['title']] = $definition['parent'];
      }
    }
    $id = function (string $title): string {
      $nodes = \Drupal::entityTypeManager()->getStorage('node')->loadByProperties(['title' => $title]);
      return 'access_documentation.pages:' . reset($nodes)->id();
    };
    $this->assertEmpty($chain['One']);
    $this->assertSame($id('One'), $chain['Two']);
    $this->assertSame($id('Two'), $chain['Three']);
    $this->assertSame($id('Three'), $chain['Four']);
    $this->assertSame($id('Four'), $chain['Five']);
    $this->assertSame($id('One'), $chain['Sibling']);
  }

  /**
   * Moving and reordering pages updates the links without duplicates.
   */
  public function testMoveAndReorder(): void {
    $this->importer->import($this->fixture());
    $source = $this->fixture();
    $source->files['mkdocs.yml'] = <<<'YAML'
site_name: Test docs
nav:
  - Home: index.md
  - FAQ: faq.md
  - Reference:
    - Glossary: glossary.md
    - Config: getting-started/config.md
  - Getting Started:
    - getting-started/index.md
    - Install Guide: getting-started/install.md
YAML;
    $this->importer->import($source);
    $this->assertSame([
      'FAQ' => [],
      'Reference' => [
        'Glossary' => [],
        'Config' => [],
      ],
      'Getting Started' => [
        'Install Guide' => [],
      ],
    ], $this->tree());
    $this->assertSame(6, $this->countLinks());
  }

  /**
   * Retitling a page retitles its link.
   */
  public function testRetitle(): void {
    $this->importer->import($this->fixture());
    $source = $this->fixture();
    $source->files['mkdocs.yml'] = str_replace('FAQ: faq.md', 'Questions: faq.md', $source->files['mkdocs.yml']);
    $this->importer->import($source);
    $tree = $this->tree();
    $this->assertArrayHasKey('Questions', $tree);
    $this->assertArrayNotHasKey('FAQ', $tree);
    $this->assertSame(6, $this->countLinks());
  }

  /**
   * A page that leaves the nav loses its link, and gets it back.
   */
  public function testRemoveAndRestore(): void {
    $this->importer->import($this->fixture());
    $original = $this->tree();
    $source = $this->fixture();
    $source->files['mkdocs.yml'] = str_replace("    - Config: getting-started/config.md\n", '', $source->files['mkdocs.yml']);
    $this->importer->import($source);
    $this->assertSame(['Install Guide' => []], $this->tree()['Getting Started']);
    $this->assertSame(5, $this->countLinks());

    $this->importer->import($this->fixture());
    $this->assertSame($original, $this->tree());
    $this->assertSame(6, $this->countLinks());
  }

  /**
   * A hand-made link in the same menu is left alone.
   */
  public function testHandMadeLinkUntouched(): void {
    \Drupal::service('module_installer')->install(['menu_link_content']);
    $link = MenuLinkContent::create([
      'menu_name' => self::MENU,
      'title' => 'Hand made',
      'link' => ['uri' => 'internal:/some/path'],
      'weight' => 7,
    ]);
    $link->save();
    $uuid = $link->uuid();
    $before = \Drupal::service('plugin.manager.menu.link')->getDefinition('menu_link_content:' . $uuid);

    $this->importer->import($this->fixture());
    $this->importer->import($this->fixture(), TRUE);

    $this->assertSame($before, \Drupal::service('plugin.manager.menu.link')->getDefinition('menu_link_content:' . $uuid));
    $this->assertCount(1, MenuLinkContent::loadMultiple());
    $this->assertArrayHasKey('Hand made', $this->tree());
    $this->assertSame(6, $this->countLinks());
  }

  /**
   * Markup in a title is escaped when the menu is rendered.
   */
  public function testTitleEscapedWhenRendered(): void {
    $source = $this->fixture();
    $source->files['mkdocs.yml'] = str_replace('FAQ: faq.md', '"<script>alert(1)</script>": faq.md', $source->files['mkdocs.yml']);
    $this->importer->import($source);
    $menu_tree = \Drupal::menuTree();
    $tree = $menu_tree->load(self::MENU, new MenuTreeParameters());
    $tree = $menu_tree->transform($tree, [
      ['callable' => 'menu.default_tree_manipulators:checkAccess'],
      ['callable' => 'menu.default_tree_manipulators:generateIndexAndSort'],
    ]);
    $build = $menu_tree->build($tree);
    $html = (string) \Drupal::service('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    $this->assertStringNotContainsString('<script>', $html);
  }

  /**
   * The deriver returns nothing, and does not throw, without the fields.
   */
  public function testDeriverWithoutFields(): void {
    $types = $this->createMock(EntityTypeManagerInterface::class);
    $types->method('hasDefinition')->willReturn(TRUE);
    $types->expects($this->never())->method('getStorage');
    $fields = $this->createMock(EntityFieldManagerInterface::class);
    $fields->method('getFieldStorageDefinitions')->willReturn([]);
    $deriver = new DocumentationMenuLinks($types, $fields);
    $this->assertSame([], $deriver->getDerivativeDefinitions(['id' => 'access_documentation.pages']));

    $types = $this->createMock(EntityTypeManagerInterface::class);
    $types->method('hasDefinition')->willReturn(FALSE);
    $fields = $this->createMock(EntityFieldManagerInterface::class);
    $fields->expects($this->never())->method('getFieldStorageDefinitions');
    $deriver = new DocumentationMenuLinks($types, $fields);
    $this->assertSame([], $deriver->getDerivativeDefinitions(['id' => 'access_documentation.pages']));
  }

  /**
   * A failed menu rebuild is not recorded, so a retry is not skipped.
   */
  public function testRebuildFailureIsRetried(): void {
    $menu = $this->createMock(MenuLinkManagerInterface::class);
    $menu->method('rebuild')->willThrowException(new \RuntimeException('Rebuild failed'));
    $importer = new DocumentationImporter(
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
      $menu,
    );
    $source = $this->fixture();
    try {
      $importer->import($source);
      $this->fail('Expected an exception.');
    }
    catch (\RuntimeException $e) {
      $this->assertSame('Rebuild failed', $e->getMessage());
    }
    $this->assertNull(\Drupal::state()->get(DocumentationImporter::STATE_KEY));

    $result = $this->importer->import($source);
    $this->assertFalse($result->skipped);
    $this->assertSame(6, $this->countLinks());
  }

}
