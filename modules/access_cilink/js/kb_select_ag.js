(function ($, Drupal, once) {
  Drupal.behaviors.accessCilinkKbSelectAg = {
    attach(context) {
      once('kb-select-ag', '#edit-field-ag-nodes-select', context).forEach(function (select) {
        const $select = $(select);
        const $item = $('.js-form-item-field-ag-nodes-select');
        let choices = null;
        if (window.Choices) {
          choices = new window.Choices(select, {
            shouldSort: false,
            allowHTML: false,
            searchResultLimit: -1,
            itemSelectText: '',
          });
          $select.data('choices', choices);
        }

        // Select the picked affinity group in #edit-affinity-group too.
        // Choices fires a native change event on the select when an item is
        // picked.
        select.addEventListener('change', function () {
          $('#edit-affinity-group').val(select.value).trigger('change');
        });

        // The approved checkbox locks the affinity group picker.
        function setDisabled(disabled) {
          $select.prop('disabled', disabled);
          $item.toggleClass('form-disabled', disabled);
          if (choices) {
            choices[disabled ? 'disable' : 'enable']();
          }
        }
        setDisabled($('#edit-approved').is(':checked'));
        $('#edit-approved').on('change', function () {
          setDisabled($(this).is(':checked'));
        });
      });
    },
  };
})(jQuery, Drupal, once);
