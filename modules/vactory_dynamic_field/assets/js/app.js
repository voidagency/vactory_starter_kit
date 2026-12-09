/**
 * @file
 * Javascript file for vactory_dynamic_field
 */

(function ($, window, Drupal) {
  Drupal.behaviors.vactory_dynamic_field = {
    attach: function attach() {
      $(document).ajaxComplete(function() {
        // Check if updating templates weights & deltas is required.
        if ($('.update-templates-deltas').length) {
          var addMore = $('fieldset.update-templates-deltas').attr('add-more-button');
          if (addMore) {
            $('input[name="' + addMore + '"]').trigger('mousedown');
          }
        }

        if ($('fieldset.multiple-choose-template').length) {
          var isFirstFounded = false;
          $('.field--type-field-wysiwyg-dynamic').each(function(i, el){
            isFirstFounded = false;
            $(el).find('.multiple-choose-template').closest('tbody').find('tr').each(function(index, item){
              if($(item).find('.multiple-choose-template').length > 0){
                if(!isFirstFounded) {
                  isFirstFounded = true;
                }
                else {
                  $(item).find('.multiple-choose-template').closest('tr').hide();
                }
              }

            })
          })
        }
      });
    }
  }

  // Lets the CKEditor dialogs opened from a jQuery UI dialog take the focus.
  // jQuery UI Dialog is only on the pages that open a dialog
  // (core/drupal.dialog, possibly loaded later by AJAX): wrap its
  // _allowInteraction once it is there, and again only if it was replaced.
  Drupal.behaviors.allowChildDialogInteraction = {
    attach: function attach() {
      if (!$.ui || !$.ui.dialog) {
        return;
      }
      let proto = $.ui.dialog.prototype;
      let orig_allowInteraction = proto._allowInteraction;
      if (orig_allowInteraction.vactoryAllowChildDialog) {
        return;
      }
      proto._allowInteraction = function(event) {
        if ($(event.target).closest('.cke_dialog').length) {
          return true;
        }
        return orig_allowInteraction.apply(this, arguments);
      };
      proto._allowInteraction.vactoryAllowChildDialog = true;
    }
  };
})(jQuery, window, Drupal);
