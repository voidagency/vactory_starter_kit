/**
 * @file
 * Javascript file for drag and drop feature for vactory_dynamic_field.
 */

(function ($, Drupal, once) {
  Drupal.behaviors.DynamicFieldDragAndDrop = {
    attach: function attach(context) {
      // The components list exists only in the modal of a multiple template,
      // and is replaced on each AJAX rebuild of the modal form: initialize
      // Sortable once per list element, only when it is there.
      once('df-sortable-components', '#sortable-components', context).forEach(function (component) {
        new Sortable(component, {
          handle: '.df-components-sortable-handler',
          animation: 150,
          onEnd: function () {
            $(component).find('.df-components-weight').each(function (index) {
              $(this).val(index + 1);
            });
          }
        });
      });
    }
  };
})(jQuery, Drupal, once);
