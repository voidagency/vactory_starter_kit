//== UniteGallery.
//
//## Tiles Nested.
(function ($, Drupal, once) {
  "use strict";

  Drupal.behaviors.UniteGalleryGridDisplay = {
    attach: function (context, settings) {
      // Once per gallery: unitegallery rebuilds the children of the element;
      // a second call reads its own markup and throws "The item should not be
      // image type" (Redmine #73206).
      once('vactory-unitegallery', '#gallery-grid', context).forEach(function (gallery) {
        const $gallery = $(gallery);
        $gallery.unitegallery({
          gallery_theme: "grid",
          theme_panel_position: $gallery.data('position'),
          slider_control_zoom: ($gallery.data('zoom') !== undefined) ? $gallery.data('zoom') : false,
          gridpanel_vertical_scroll: ($gallery.data('arrows-vertical') !== undefined) ? $gallery.data('arrows-vertical') : false, /* it work if position is left or right by seting arrows at the bottom */
          gridpanel_grid_align: "top",
          grid_num_cols: ($gallery.data('gridnumcols') !== undefined) ? $gallery.data('gridnumcols') : 2,
          slider_enable_arrows: ($gallery.data('arrowsenable') !== undefined) ? $gallery.data('arrowsenable') : false,
          slider_enable_text_panel: ($gallery.data('disabletext') !== undefined) ? !$gallery.data('disabletext') : false,
        });
      });
    }
  };
})(jQuery, Drupal, once);
