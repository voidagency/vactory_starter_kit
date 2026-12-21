<?php

namespace Drupal\vactory_core\TwigExtension;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Placeholder images built by the profile, for previews and examples.
 *
 * The previews of the dynamic field widgets (static.html.twig) loaded their
 * images from an external placeholder service: the back office depended on it
 * (Redmine #72981). The image is an inline SVG (data URI): no request, and the
 * exact width and height asked, as the external service gave, so a template
 * that does not size its images keeps its layout.
 */
class PlaceholderImageExtension extends AbstractExtension {

  /**
   * Largest side accepted, in pixels.
   */
  public const MAX_SIDE = 4000;

  /**
   * {@inheritdoc}
   */
  public function getFunctions(): array {
    return [
      new TwigFunction('vactory_placeholder_image', [static::class, 'placeholderImage']),
    ];
  }

  /**
   * Data URI of a neutral gradient image of the size given.
   *
   * @param int $width
   *   Width of the image, in pixels.
   * @param int $height
   *   Height of the image, in pixels.
   *
   * @return string
   *   A data:image/svg+xml URI, usable in src, data-src and CSS url().
   */
  public static function placeholderImage(int $width = 1, int $height = 1): string {
    $width = min(max($width, 1), self::MAX_SIDE);
    $height = min(max($height, 1), self::MAX_SIDE);
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $width . '" height="' . $height . '" viewBox="0 0 ' . $width . ' ' . $height . '" preserveAspectRatio="none">'
      . '<defs><linearGradient id="g" x1="0" y1="0" x2="0" y2="1">'
      . '<stop offset="0" stop-color="#1f4e79"/><stop offset="1" stop-color="#9dc3e6"/>'
      . '</linearGradient></defs>'
      . '<rect width="100%" height="100%" fill="url(#g)"/></svg>';
    return 'data:image/svg+xml,' . rawurlencode($svg);
  }

}
