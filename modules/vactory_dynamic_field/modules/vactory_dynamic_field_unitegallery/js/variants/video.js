//== UniteGallery.
//
//## Tiles Nested.
(function ($, Drupal, once) {
  "use strict";

  Drupal.behaviors.UniteGalleryVideoDisplay = {
    attach: function (context, settings) {
      // Once per gallery: unitegallery rebuilds the children of the element;
      // a second call reads its own markup and throws "The item should not be
      // image type" (Redmine #73206).
      once('vactory-unitegallery', '#gallery-video', context).forEach(function (gallery) {
        const $gallery = $(gallery);
        $gallery.unitegallery({
          gallery_theme: "video",
        });
      });
    }
  };
})(jQuery, Drupal, once);
