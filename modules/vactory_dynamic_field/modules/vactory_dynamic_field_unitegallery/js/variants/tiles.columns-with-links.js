//== UniteGallery.
//
//## Tiles Columns - With Links.
(function ($, Drupal, once) {
  "use strict";

  Drupal.behaviors.UniteGalleryTilesColumnsWithColumns = {
    attach: function (context, settings) {
      // Once per gallery: unitegallery rebuilds the children of the element;
      // a second call reads its own markup and throws "The item should not be
      // image type" (Redmine #73206).
      once('vactory-unitegallery', '#gallery--tiles-columns-with-links', context).forEach(function (gallery) {
        $(gallery).unitegallery({
          gallery_theme: "tiles",
          tile_border_color:"#7a7a7a",
          tile_outline_color:"#8B8B8B",
          tile_enable_shadow:true,
          tile_shadow_color:"#8B8B8B",
          tile_overlay_opacity:0.3,
          tile_show_link_icon:true,
          tile_image_effect_type:"sepia",
          tile_image_effect_reverse:true,
          tile_enable_textpanel:true,
          lightbox_textpanel_title_color:"e5e5e5",
          tiles_col_width:230,
          tiles_space_between_cols:20
        });
      });
    }
  };
})(jQuery, Drupal, once);
