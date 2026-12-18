<?php

declare(strict_types=1);

namespace Drupal\Tests\access_affinitygroup\Kernel;

use Drupal\Core\Render\RenderContext;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\access_affinitygroup\Traits\AskCiKernelTrait;

/**
 * Tests the Ci Community (Ask.CI recent topics) block.
 *
 * @coversDefaultClass \Drupal\access_affinitygroup\Plugin\Block\CiCommunity
 * @group access_affinitygroup
 */
class CiCommunityBlockTest extends KernelTestBase {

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

  const URI = 'https://ask.cyberinfrastructure.org/c/cloud-computing/66';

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
    $block = $this->container->get('plugin.manager.block')->createInstance('Ci Community');
    return $this->container->get('renderer')->executeInRenderContext(new RenderContext(), fn() => $block->build());
  }

  /**
   * Builds a list of topics.
   */
  protected function topics(int $count): array {
    $topics = [];
    for ($i = 1; $i <= $count; $i++) {
      $topics[] = [
        'id' => 100 + $i,
        'title' => "Topic number $i",
        'slug' => "topic-$i",
        // Newest first.
        'last_update' => 1700000000 - $i * 86400,
      ];
    }
    return $topics;
  }

  /**
   * An empty store builds without error and carries the cache tag.
   */
  public function testEmptyStore(): void {
    $node = $this->createAskCiGroup(self::URI);
    $this->setRouteNode($node);
    $build = $this->buildBlock();
    $this->assertIsArray($build);
    $this->assertContains('askci:category:66', $build['#cache']['tags']);
    $this->assertArrayNotHasKey('ask-ci', $build);
  }

  /**
   * Seeded topics render five rows, newest first, with links and tags.
   */
  public function testSeededTopics(): void {
    $node = $this->createAskCiGroup(self::URI);
    $this->setRouteNode($node);
    $this->seedAskCi('category:66', $this->topics(7));

    $build = $this->buildBlock();
    $this->assertContains('askci:category:66', $build['#cache']['tags']);
    $this->assertContains('node:' . $node->id(), $build['#cache']['tags']);
    $this->assertCount(5, $build['ask-ci']['#rows']);

    $html = (string) $this->container->get('renderer')->renderRoot($build);
    $this->assertSame(5, substr_count($html, 'https://ask.cyberinfrastructure.org/t/topic-'));
    $this->assertStringContainsString('https://ask.cyberinfrastructure.org/t/topic-1/101', $html);
    $this->assertStringContainsString('https://ask.cyberinfrastructure.org/t/topic-5/105', $html);
    $this->assertStringNotContainsString('Topic number 6', $html);
    $this->assertLessThan(strpos($html, 'Topic number 2'), strpos($html, 'Topic number 1'));
    $this->assertStringContainsString('View on Ask.CI', $html);
    $this->assertMatchesRegularExpression('#<a[^>]+href="' . preg_quote(self::URI, '#') . '"[^>]*>View on Ask\.CI#', $html);
  }

  /**
   * A topic title with markup is escaped.
   */
  public function testTitleEscaped(): void {
    $node = $this->createAskCiGroup(self::URI);
    $this->setRouteNode($node);
    $topics = $this->topics(1);
    $topics[0]['title'] = '<script>alert(1)</script>';
    $this->seedAskCi('category:66', $topics);

    $build = $this->buildBlock();
    $html = (string) $this->container->get('renderer')->renderRoot($build);
    $this->assertStringNotContainsString('<script>alert(1)', $html);
    $this->assertStringContainsString('&lt;script&gt;', $html);
  }

}
