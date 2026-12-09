(function ($, Drupal) {

  'use strict';

  /**
   * Sets the language of the bootstrap-datepicker plugin.
   *
   * The plugin is not part of this library: the theme loads it (the vactory
   * theme does). Under a theme without it, do nothing.
   */
  Drupal.behaviors.vactoryViewsDatePicker = {
    attach: function (context, settings) {
      if (!$.fn.datepicker || !$.fn.datepicker.defaults || !settings.vactory_views) {
        return;
      }
      $.fn.datepicker.defaults.language = settings.vactory_views.langcode;
    }
  };

}(jQuery, Drupal));
