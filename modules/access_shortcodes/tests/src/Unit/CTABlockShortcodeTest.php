<?php

namespace Drupal\Tests\access_shortcodes\Unit;

use Drupal\access_shortcodes\Plugin\Shortcode\CTABlockShortcode;
use Drupal\Core\Render\RendererInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the CTA block shortcode heading allowlist.
 *
 * The template prints the heading attribute as a tag name, so process() must
 * only pass h2-h6 through and fall back to h2 for anything else.
 */
#[CoversClass(CTABlockShortcode::class)]
#[Group('access_shortcodes')]
class CTABlockShortcodeTest extends UnitTestCase {

  /**
   * The render array the shortcode last handed to the renderer.
   *
   * @var array<string, mixed>
   */
  protected array $rendered = [];

  /**
   * The shortcode plugin under test.
   */
  protected CTABlockShortcode $shortcode;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $renderer = $this->createMock(RendererInterface::class);
    $renderer->method('renderInIsolation')
      ->willReturnCallback(function (array &$elements): string {
        $this->rendered = $elements;
        return 'rendered';
      });

    $this->shortcode = new CTABlockShortcode(
      [],
      'cta_block',
      ['provider' => 'access_shortcodes'],
      $renderer,
    );
  }

  /**
   * Tests that the heading attribute is limited to h2-h6.
   */
  #[DataProvider('headingProvider')]
  public function testHeadingIsLimitedToH2ThroughH6(?string $heading, string $expected): void {
    $attributes = $heading === NULL ? [] : ['heading' => $heading];

    $this->assertSame('rendered', $this->shortcode->process($attributes, ''));
    $this->assertSame($expected, $this->rendered['#heading']);
  }

  /**
   * Provides heading attribute values and the tag each should render as.
   *
   * @return array<string, array{?string, string}>
   *   The heading attribute (NULL when omitted) and the expected tag.
   */
  public static function headingProvider(): array {
    return [
      'h3 stays h3' => ['h3', 'h3'],
      'uppercase H4 becomes h4' => ['H4', 'h4'],
      'surrounding whitespace is trimmed' => [' h5 ', 'h5'],
      'h6 stays h6' => ['h6', 'h6'],
      'h1 falls back to h2' => ['h1', 'h2'],
      'script falls back to h2' => ['script', 'h2'],
      'markup falls back to h2' => ['h3 onclick="x"', 'h2'],
      'empty falls back to h2' => ['', 'h2'],
      'missing falls back to h2' => [NULL, 'h2'],
    ];
  }

  /**
   * Tests that the other attributes reach the template unchanged.
   */
  public function testOtherAttributesPassThrough(): void {
    $this->shortcode->process([
      'heading' => 'h3',
      'bg' => '/bg.jpg',
      'img' => '/logo.png',
      'alt' => 'Logo',
      'title' => 'Join us',
      'btnlink' => 'https://example.com',
      'btntext' => 'Sign up',
    ], '');

    $this->assertSame('shortcode_cta_block', $this->rendered['#theme']);
    $this->assertSame('/bg.jpg', $this->rendered['#bg']);
    $this->assertSame('/logo.png', $this->rendered['#img']);
    $this->assertSame('Logo', $this->rendered['#alt']);
    $this->assertSame('Join us', $this->rendered['#title']);
    $this->assertSame('https://example.com', $this->rendered['#btnlink']);
    $this->assertSame('Sign up', $this->rendered['#btntext']);
  }

}
