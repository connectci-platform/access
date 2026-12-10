<?php

namespace Drupal\access_shortcodes\Plugin\Shortcode;

use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\shortcode\Attribute\Shortcode;
use Drupal\shortcode\Plugin\ShortcodeBase;

/**
 * Provides a shortcode for square content boxes.
 */
#[Shortcode(
  id: 'square',
  title: new TranslatableMarkup('Square'),
  description: new TranslatableMarkup('Builds a square content box.'),
)]
class SquareShortcode extends ShortcodeBase {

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
      'icon' => '',
      'alt' => '',
      'title' => '',
      'text' => '',
      'link' => '',
      'color' => '',
      'fliptext' => '',
      'flipbtntext' => '',
    ],
      $attributes
    );

    $icon = $attributes['icon'];
    $alt = $attributes['alt'];
    $title = $attributes['title'];
    $text = $attributes['text'];
    $link = $attributes['link'];
    $color = $attributes['color'];
    $flipText = $attributes['fliptext'];
    $flipBtnText = $attributes['flipbtntext'];

    $output = [
      '#theme' => 'shortcode_square',
      '#icon' => $icon,
      '#alt' => $alt,
      '#title' => $title,
      '#text' => $text,
      '#link' => $link,
      '#color' => ($color == '') ? 'dark-teal' : $color,
      '#flipText' => $flipText,
      '#flipBtnText' => $flipBtnText,
    ];

    return $this->render($output);
  }

  /**
   * {@inheritdoc}
   */
  public function tips($long = FALSE) {
    $output = [];
    $output[] = '<p><strong>' . $this->t('[square icon="/path/to/img" alt="alt text" title="Title" text="Your text here" link="https://example.com" color="optional TailwindCSS color name" flipText="Optional flip text" flipBtnText="Optional text for flip button"][/square]') . '</strong>';
    if ($long) {
      $output[] = $this->t('Builds a square content box.') . '</p>';
    }
    else {
      $output[] = $this->t('Builds a square content box.') . '</p>';
    }

    return implode(' ', $output);
  }

}
