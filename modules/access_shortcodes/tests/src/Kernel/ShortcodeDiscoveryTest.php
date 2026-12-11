<?php

namespace Drupal\Tests\access_shortcodes\Kernel;

use Drupal\access_shortcodes\Plugin\Shortcode\AccordionShortcode;
use Drupal\access_shortcodes\Plugin\Shortcode\CTABlockShortcode;
use Drupal\access_shortcodes\Plugin\Shortcode\IconBlockShortcode;
use Drupal\access_shortcodes\Plugin\Shortcode\SquareShortcode;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the shortcode plugin manager discovers the ACCESS shortcodes.
 *
 * Shortcode 3.0 discovers plugins by the #[Shortcode] attribute. If a plugin
 * loses or breaks its attribute, it drops out of discovery and its tag stops
 * rendering with no error, so this guards each plugin's definition.
 */
#[Group('access_shortcodes')]
#[RunTestsInSeparateProcesses]
class ShortcodeDiscoveryTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   *
   * The access module dependency is not enabled: plugin discovery only needs
   * the access_shortcodes namespace registered.
   */
  protected static $modules = [
    'system',
    'user',
    'filter',
    'shortcode',
    'access_shortcodes',
  ];

  /**
   * Tests that each ACCESS shortcode is discovered with its definition.
   */
  #[DataProvider('shortcodeProvider')]
  public function testShortcodeIsDiscovered(string $id, string $class, string $title): void {
    /** @var \Drupal\shortcode\ShortcodePluginManager $manager */
    $manager = $this->container->get('plugin.manager.shortcode');

    $definition = $manager->getDefinition($id, FALSE);
    $this->assertNotNull($definition, "Shortcode '$id' is discovered.");
    $this->assertSame($class, $definition['class']);
    $this->assertSame('access_shortcodes', $definition['provider']);
    $this->assertSame($title, (string) $definition['title']);

    $this->assertInstanceOf($class, $manager->createInstance($id));
  }

  /**
   * Provides the ACCESS shortcode IDs, classes and titles.
   *
   * @return array<string, array{string, class-string, string}>
   *   The plugin ID, plugin class and title.
   */
  public static function shortcodeProvider(): array {
    return [
      'accordion' => ['accordion', AccordionShortcode::class, 'Accordion'],
      'square' => ['square', SquareShortcode::class, 'Square'],
      'cta_block' => ['cta_block', CTABlockShortcode::class, 'CTA Block'],
      'icon_block' => ['icon_block', IconBlockShortcode::class, 'Icon Block'],
    ];
  }

}
