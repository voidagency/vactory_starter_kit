/**
 * @file
 * vactory_views behaviors.
 */

(function ($, Drupal) {

    'use strict';

    /**
     * Add masonry.
     */
    Drupal.behaviors.vactoryViewsMasonry = {
        attach: function (context, settings) {

            // The masonry plugin comes from the front theme, not from this
            // library: without it, do nothing (Redmine #73204).
            if (!$.fn.masonry) {
                return;
            }

            $('.mansory-grid').masonry();

            $('.vactory-masonry').each(function () {
                // Grab layout.
                var $grid = $(this);

                // Grab views masonry settings (absent or invalid: defaults).
                var $settings_views = {};
                try {
                    $settings_views = JSON.parse($grid.attr('data-settings') || '{}');
                }
                catch (e) {
                    $settings_views = {};
                }

                // Default settings.
                var $settings_defaults = {
                    // options
                    itemSelector: '.mansory-grid-item'
                };

                // Merge views settings with defaults.
                var $settings = $.extend({}, $settings_defaults, $settings_views);

                // Initialize.
                $grid.masonry($settings);
            });

        }
    };

}(jQuery, Drupal));
