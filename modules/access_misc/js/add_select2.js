(function ($, Drupal, once) {
  Drupal.behaviors.accessMiscAddSelect = {
    attach(context) {
      once('access-misc-add-select', '#edit-field-affected-infrastructure-target-id', context).forEach(function (select) {
        // Alphabetize the options in the affected resources list, keeping All
        // first. jQuery 4 removed .sort() from jQuery objects, so sort a
        // plain array.
        const selected = $(select).val();
        const options = Array.from(select.options).sort(function (a, b) {
          if (a.value === 'All') {
            return -1;
          }
          if (b.value === 'All') {
            return 1;
          }
          return a.text.localeCompare(b.text);
        });
        $(select).empty().append(options).val(selected);
        if (window.Choices && !$(select).data('choices')) {
          $(select).data('choices', new window.Choices(select, {
            shouldSort: false,
            allowHTML: false,
            searchResultLimit: -1,
            itemSelectText: '',
            removeItemButton: select.multiple,
          }));
        }
      });
    },
  };
})(jQuery, Drupal, once);
