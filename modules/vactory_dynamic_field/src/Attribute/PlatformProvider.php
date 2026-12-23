<?php

namespace Drupal\vactory_dynamic_field\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines a dynamic field platform provider plugin.
 *
 * Replaces the @PlatformProvider annotation, deprecated by the core
 * (annotations, drupal:11.2.0; managers without attribute removed from
 * drupal:12.0.0); plugins declared by annotation are still discovered (Redmine
 * #73149).
 *
 * @see \Drupal\vactory_dynamic_field\Annotation\PlatformProvider
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class PlatformProvider extends Plugin {

  /**
   * Constructs a PlatformProvider attribute.
   *
   * @param string $id
   *   The plugin ID.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $title
   *   (optional) The title of the plugin.
   * @param class-string|null $deriver
   *   (optional) The deriver class.
   */
  public function __construct(
    public readonly string $id,
    public readonly ?TranslatableMarkup $title = NULL,
    public readonly ?string $deriver = NULL,
  ) {}

}
