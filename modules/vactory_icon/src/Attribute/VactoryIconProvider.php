<?php

namespace Drupal\vactory_icon\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines a vactory icon provider plugin.
 *
 * Replaces the @VactoryIconProvider annotation, deprecated by the core
 * (annotations, drupal:11.2.0); plugins declared by annotation are still
 * discovered.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class VactoryIconProvider extends Plugin {

  /**
   * Constructs a VactoryIconProvider attribute.
   *
   * @param string $id
   *   The plugin ID.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $description
   *   The name of the provider, shown in the settings form.
   * @param class-string|null $deriver
   *   (optional) The deriver class.
   */
  public function __construct(
    public readonly string $id,
    public readonly ?TranslatableMarkup $description = NULL,
    public readonly ?string $deriver = NULL,
  ) {}

}
