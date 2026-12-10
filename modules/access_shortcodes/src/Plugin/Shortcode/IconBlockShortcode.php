<?php

namespace Drupal\access_shortcodes\Plugin\Shortcode;

use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\shortcode\Attribute\Shortcode;
use Drupal\shortcode\Plugin\ShortcodeBase;

/**
 * Provides a shortcode for icon blocks.
 */
#[Shortcode(
  id: 'icon_block',
  title: new TranslatableMarkup('Icon Block'),
  description: new TranslatableMarkup('Builds a div with an icon and a title.'),
)]
class IconBlockShortcode extends ShortcodeBase {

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
      'img' => '',
      'alt' => '',
      'title' => '',
      'text' => '',
      'link' => '',
      'boxed' => '',
      'btnlink' => '',
      'btntext' => '',
    ],
      $attributes
    );

    $img = $attributes['img'];
    $alt = $attributes['alt'];
    $title = $attributes['title'];
    $text = $attributes['text'];
    $link = $attributes['link'];
    $boxed = $attributes['boxed'];
    $btnlink = $attributes['btnlink'];
    $btntext = $attributes['btntext'];

    $output = [
      '#theme' => 'shortcode_icon_block',
      '#img' => $img,
      '#alt' => $alt,
      '#title' => $title,
      '#text' => $text,
      '#link' => $link,
      '#boxed' => $boxed,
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
    $output[] = '<p><strong>' . $this->t('[icon_block img="image url" alt="alt text for image" title="Your title here" text="Your text here" link="Link for icon box" boxed="boxed" btnLink="https://example.com" btnText="Optional button Link"][/icon_block]') . '</strong> ';
    if ($long) {
      $output[] = $this->t('Builds an icon box with the image that you specify and the title text.') . '</p>';
    }
    else {
      $output[] = $this->t('Builds an icon box.') . '</p>';
    }

    return implode(' ', $output);
  }

}
