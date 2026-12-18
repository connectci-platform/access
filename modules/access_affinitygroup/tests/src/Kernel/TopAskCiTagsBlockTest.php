<?php

declare(strict_types=1);

namespace Drupal\Tests\access_affinitygroup\Kernel;

use Drupal\Core\Render\RenderContext;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\access_affinitygroup\Traits\AskCiKernelTrait;

/**
 * Tests the Top Tags from Ask.CI block.
 *
 * @coversDefaultClass \Drupal\access_affinitygroup\Plugin\Block\TopAskCiTags
 * @group access_affinitygroup
 */
class TopAskCiTagsBlockTest extends KernelTestBase {

  use AskCiKernelTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'text',
    'filter',
    'taxonomy',
    'webform',
    'block',
    'link',
    'access',
    'flag',
    'domain',
    'access_cilink',
    'access_affinitygroup',
    'key',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpAskCi();
  }

  /**
   * Builds the block.
   */
  protected function buildBlock(): array {
    $block = $this->container->get('plugin.manager.block')->createInstance('Top Tags from Ask.CI');
    return $this->container->get('renderer')->executeInRenderContext(new RenderContext(), fn() => $block->build());
  }

  /**
   * With no stored tags the block is empty but carries the cache tag.
   */
  public function testEmpty(): void {
    $build = $this->buildBlock();
    $this->assertContains('askci:latest', $build['#cache']['tags']);
    $this->assertArrayNotHasKey('ask-ci', $build);
  }

  /**
   * Ten stored tags render as ten links, and no HTTP request is made.
   */
  public function testSeeded(): void {
    $tags = [];
    for ($i = 1; $i <= 12; $i++) {
      $tags[] = "tag$i";
    }
    $this->seedAskCi('latest', $tags);

    $build = $this->buildBlock();
    $this->assertContains('askci:latest', $build['#cache']['tags']);
    $html = (string) $this->container->get('renderer')->renderRoot($build);
    $this->assertSame(10, substr_count($html, 'https://ask.cyberinfrastructure.org/tag/tag'));
    $this->assertStringContainsString('https://ask.cyberinfrastructure.org/tag/tag1"', $html);
    $this->assertStringNotContainsString('tag11', $html);
  }

}
