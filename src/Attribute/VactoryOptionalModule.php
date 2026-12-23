<?php

namespace Drupal\vactory_starter_kit\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines an optional module plugin.
 *
 * Replaces the @VactoryOptionalModule annotation, deprecated by the core
 * (annotations, drupal:11.2.0; managers without attribute removed from
 * drupal:12.0.0); plugins declared by annotation are still discovered (Redmine
 * #73149).
 *
 * @see \Drupal\vactory_starter_kit\Annotation\VactoryOptionalModule
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class VactoryOptionalModule extends Plugin {

  /**
   * Constructs a VactoryOptionalModule attribute.
   *
   * @param string $id
   *   The plugin ID.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $label
   *   (optional) The human-readable name of the module.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $description
   *   (optional) The description of the module.
   * @param string|null $type
   *   (optional) The type: "module" or "theme".
   * @param int $weight
   *   (optional) The weight of the plugin in relation to other plugins.
   * @param bool $standardlyEnabled
   *   (optional) Whether the module is enabled in the standard installation.
   * @param class-string|null $deriver
   *   (optional) The deriver class.
   */
  public function __construct(
    public readonly string $id,
    public readonly ?TranslatableMarkup $label = NULL,
    public readonly ?TranslatableMarkup $description = NULL,
    public readonly ?string $type = NULL,
    public readonly int $weight = 0,
    public readonly bool $standardlyEnabled = FALSE,
    public readonly ?string $deriver = NULL,
  ) {}

}
