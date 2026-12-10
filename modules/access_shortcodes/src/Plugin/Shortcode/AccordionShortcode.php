<?php

namespace Drupal\access_shortcodes\Plugin\Shortcode;

use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\shortcode\Attribute\Shortcode;
use Drupal\shortcode\Plugin\ShortcodeBase;

/**
 * Provides a shortcode for accordion blocks.
 */
#[Shortcode(
  id: 'accordion',
  title: new TranslatableMarkup('Accordion'),
  description: new TranslatableMarkup('Builds an accordion with a summary and extended text.'),
)]
class AccordionShortcode extends ShortcodeBase {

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
      'summary' => '',
      'summarytag' => '',
      'text' => '',
      'color' => '',
    ],
      $attributes
    );

    $summary = $attributes['summary'];
    $summary_tag = $attributes['summarytag'];
    $text = $attributes['text'];
    $color = $attributes['color'];

    $output = [
      '#theme' => 'shortcode_accordion',
      '#summary' => $summary,
      '#summarytag' => $summary_tag,
      '#text' => $text,
      '#color' => ($color == '') ? 'bg-light-teal' : $color,
    ];

    return $this->render($output);
  }

  /**
   * {@inheritdoc}
   */
  public function tips($long = FALSE) {
    $output = [];
    $output[] = '<p><strong>' . $this->t('[accordion summary="Question" summarytag="h3" text="Your text here" color="bg-light-teal"][/accordion]') . '</strong>';
    if ($long) {
      $output[] = $this->t('Builds an accordion with summary, text and color.') . '</p>';
    }
    else {
      $output[] = $this->t('Builds an accordion with summary, text and color.') . '</p>';
    }

    return implode(' ', $output);
  }

}
