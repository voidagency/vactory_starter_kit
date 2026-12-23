<?php

namespace Drupal\vactory_decoupled_revalidator\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines a revalidator plugin.
 *
 * Replaces the @Revalidator annotation, deprecated by the core (annotations,
 * drupal:11.2.0; managers without attribute removed from drupal:12.0.0);
 * plugins declared by annotation are still discovered (Redmine #73149).
 *
 * @see \Drupal\vactory_decoupled_revalidator\Annotation\Revalidator
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class Revalidator extends Plugin {

  /**
   * Constructs a Revalidator attribute.
   *
   * @param string $id
   *   The plugin ID.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $label
   *   (optional) The human-readable name of the plugin.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $description
   *   (optional) The description of the plugin.
   * @param class-string|null $deriver
   *   (optional) The deriver class.
   */
  public function __construct(
    public readonly string $id,
    public readonly ?TranslatableMarkup $label = NULL,
    public readonly ?TranslatableMarkup $description = NULL,
    public readonly ?string $deriver = NULL,
  ) {}

}
