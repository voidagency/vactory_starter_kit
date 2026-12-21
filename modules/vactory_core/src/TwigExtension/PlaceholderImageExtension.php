<?php

namespace Drupal\vactory_core\TwigExtension;

use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Placeholder images shipped by the profile, for previews and examples.
 *
 * The previews of the dynamic field widgets (static.html.twig) loaded their
 * images from an external placeholder service: the back office depended on it
 * (Redmine #72981). The images are shipped by vactory_core, one per aspect
 * ratio; the closest ratio to the size asked is served.
 */
class PlaceholderImageExtension extends AbstractExtension {

  /**
   * Shipped images, by file name: width and height.
   */
  public const IMAGES = [
    'placeholder-2x3.jpg' => [400, 600],
    'placeholder-1x1.jpg' => [600, 600],
    'placeholder-5x3.jpg' => [800, 480],
    'placeholder-2x1.jpg' => [1200, 600],
    'placeholder-7x3.jpg' => [1400, 600],
    'placeholder-10x3.jpg' => [2000, 600],
    'placeholder-6x1.jpg' => [2400, 400],
  ];

  /**
   * Directory of the images, relative to vactory_core.
   */
  public const DIRECTORY = 'assets/images/placeholder';

  public function __construct(
    protected ModuleExtensionList $moduleList,
    protected FileUrlGeneratorInterface $fileUrlGenerator,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFunctions(): array {
    return [
      new TwigFunction('vactory_placeholder_image', [$this, 'placeholderImage']),
    ];
  }

  /**
   * URL of the shipped image closest in aspect ratio to the size given.
   *
   * @param int $width
   *   Width of the image displayed, in pixels.
   * @param int $height
   *   Height of the image displayed, in pixels.
   *
   * @return string
   *   Root-relative URL of an image shipped by vactory_core.
   */
  public function placeholderImage(int $width = 1, int $height = 1): string {
    $path = $this->moduleList->getPath('vactory_core') . '/' . self::DIRECTORY . '/' . static::closest($width, $height);
    return $this->fileUrlGenerator->generateString($path);
  }

  /**
   * File name of the shipped image closest in aspect ratio.
   */
  public static function closest(int $width, int $height): string {
    $ratio = log(max($width, 1) / max($height, 1));
    $best = '';
    $distance = INF;
    foreach (self::IMAGES as $name => [$image_width, $image_height]) {
      $current = abs(log($image_width / $image_height) - $ratio);
      if ($current < $distance) {
        $best = $name;
        $distance = $current;
      }
    }
    return $best;
  }

}
