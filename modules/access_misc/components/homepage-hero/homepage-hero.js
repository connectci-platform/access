/**
 * @file
 * Opens the on-page chat widget from the homepage hero.
 *
 * Submitting the ask form or clicking an example-question chip dispatches a
 * "qa-bot:ask" event on window with the question in detail.question. There is
 * no fallback link: the full-page assistant is not approved yet.
 */
(function (Drupal, once) {
  'use strict';

  // The question most recently asked from the hero.
  let lastQuestion = '';

  /**
   * Shows or hides the "couldn't take your question" notice.
   *
   * @param {boolean} show
   *   Whether the notice should be visible.
   */
  function setNotice(show) {
    document.querySelectorAll('.homepage-hero__notice').forEach((notice) => {
      notice.hidden = !show;
    });
  }

  /**
   * Dispatches the ask event for a question.
   *
   * The chat widget cancels the event when it takes the question. If nothing
   * does (the widget did not load), the notice is shown at once; if the widget
   * takes it but cannot send it, it fires "qa-bot:ask-failed" instead.
   *
   * @param {string} question
   *   The question text; ignored when empty after trimming.
   */
  function ask(question) {
    const trimmed = (question || '').trim();
    if (trimmed === '') {
      return;
    }
    setNotice(false);
    lastQuestion = trimmed;
    const taken = !window.dispatchEvent(new CustomEvent('qa-bot:ask', {
      cancelable: true,
      detail: {question: trimmed},
    }));
    if (!taken) {
      setNotice(true);
    }
  }

  // A slow failure of an earlier question must not show the notice over a
  // later one that went through.
  window.addEventListener('qa-bot:ask-failed', (event) => {
    const question = event.detail && event.detail.question;
    if (question == null || question === lastQuestion) {
      setNotice(true);
    }
  });

  Drupal.behaviors.accessHomepageHero = {
    attach(context) {
      once('homepage-hero-ask', '.homepage-hero__search', context).forEach((form) => {
        form.addEventListener('submit', (event) => {
          event.preventDefault();
          const input = form.querySelector('input[name="q"]');
          ask(input ? input.value : '');
        });
      });

      once('homepage-hero-chip', '[data-qa-question]', context).forEach((chip) => {
        chip.addEventListener('click', (event) => {
          event.preventDefault();
          ask(chip.getAttribute('data-qa-question') || chip.textContent);
        });
      });
    },
  };
}(Drupal, once));
