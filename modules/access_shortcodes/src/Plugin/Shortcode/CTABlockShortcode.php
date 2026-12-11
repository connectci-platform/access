<?php

namespace Drupal\access_shortcodes\Plugin\Shortcode;

use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\shortcode\Attribute\Shortcode;
use Drupal\shortcode\Plugin\ShortcodeBase;

/**
 * Provides a shortcode for CTA blocks.
 */
#[Shortcode(
  id: 'cta_block',
  title: new TranslatableMarkup('CTA Block'),
  description: new TranslatableMarkup('Builds a Call-to-Action.'),
)]
class CTABlockShortcode extends ShortcodeBase {

  /**
   * {@inheritdoc}
   *
   * @param array<string, string> $attributes
   *   The shortcode attributes.
   * @param string $text
   *   The text between the shortcode tags.
   * @param string $langcode
   *   The language code.
   *
   * @return string
   *   The rendered shortcode markup.
   */
  public function process(array $attributes, string $text, string $langcode = LanguageInterface::LANGCODE_NOT_SPECIFIED): string {
    $attributes = $this->getAttributes([
      'heading' => '',
      'bg' => '',
      'img' => '',
      'alt' => '',
      'title' => '',
      'btnlink' => '',
      'btntext' => '',
    ],
      $attributes
    );

    // The template prints the heading as a tag name, so only allow h2-h6.
    $heading = strtolower(trim($attributes['heading']));
    if (!in_array($heading, ['h2', 'h3', 'h4', 'h5', 'h6'], TRUE)) {
      $heading = 'h2';
    }
    $bg = $attributes['bg'];
    $img = $attributes['img'];
    $alt = $attributes['alt'];
    $title = $attributes['title'];
    $btnlink = $attributes['btnlink'];
    $btntext = $attributes['btntext'];

    $output = [
      '#theme' => 'shortcode_cta_block',
      '#heading' => $heading,
      '#bg' => $bg,
      '#img' => $img,
      '#alt' => $alt,
      '#title' => $title,
      '#btnlink' => $btnlink,
      '#btntext' => $btntext,
    ];

    return $this->render($output);
  }

  /**
   * {@inheritdoc}
   */
  public function tips($long = FALSE) {
    $output = [];
    $output[] = '<p><strong>' . $this->t('[cta_block heading="h2" bg="/path/to/image.jpg" img="optional image url" alt="alt text for image" title="Your title here" btnLink="https://example.com" btnText="Button link"][/cta_block]') . '</strong> ';
    if ($long) {
      $output[] = $this->t('Builds a Call-to-Action.') . '</p>';
    }
    else {
      $output[] = $this->t('Builds a Call-to-Action.') . '</p>';
    }

    return implode(' ', $output);
  }

}
