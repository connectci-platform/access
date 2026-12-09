/**
 * @file
 * Opens the on-page chat widget from the homepage hero.
 *
 * Submitting the ask form or clicking an example-question chip dispatches a
 * "qa-bot:ask" event on window with the question in detail.question. Without
 * JavaScript the form and chips fall back to plain links to the assistant URL.
 */
(function (Drupal, once) {
  'use strict';

  /**
   * Dispatches the ask event for a question.
   *
   * @param {string} question
   *   The question text; ignored when empty after trimming.
   */
  function ask(question) {
    const trimmed = (question || '').trim();
    if (trimmed === '') {
      return;
    }
    window.dispatchEvent(new CustomEvent('qa-bot:ask', {detail: {question: trimmed}}));
  }

  Drupal.behaviors.accessHomepageHero = {
    attach(context) {
      once('homepage-hero-ask', '.homepage-hero__search', context).forEach((form) => {
        form.addEventListener('submit', (event) => {
          event.preventDefault();
          const input = form.querySelector('input[name="q"]');
          ask(input ? input.value : '');
        });
      });

      once('homepage-hero-chip', 'a[data-qa-question]', context).forEach((chip) => {
        chip.addEventListener('click', (event) => {
          event.preventDefault();
          ask(chip.getAttribute('data-qa-question') || chip.textContent);
        });
      });
    },
  };
}(Drupal, once));
