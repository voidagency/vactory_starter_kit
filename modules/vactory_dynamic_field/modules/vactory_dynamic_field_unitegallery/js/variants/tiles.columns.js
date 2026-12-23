//== UniteGallery.
//
//## Tiles Columns.
(function ($, Drupal, once) {
  "use strict";

  Drupal.behaviors.UniteGalleryTilesColumns = {
    attach: function (context, settings) {
      // Once per gallery: unitegallery rebuilds the children of the element;
      // a second call reads its own markup and throws "The item should not be
      // image type" (Redmine #73206).
      once('vactory-unitegallery', '#gallery--tiles-columns', context).forEach(function (gallery) {
        $(gallery).unitegallery({
          gallery_theme: "tiles",
        });
      });
    }
  };
})(jQuery, Drupal, once);
