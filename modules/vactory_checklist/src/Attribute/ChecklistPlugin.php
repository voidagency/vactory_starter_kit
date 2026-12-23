<?php

namespace Drupal\vactory_checklist\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines a checklist plugin.
 *
 * Replaces the @ChecklistPlugin annotation, deprecated by the core
 * (annotations, drupal:11.2.0; managers without attribute removed from
 * drupal:12.0.0); plugins declared by annotation are still discovered (Redmine
 * #73149).
 *
 * @see \Drupal\vactory_checklist\Annotation\ChecklistPlugin
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class ChecklistPlugin extends Plugin {

  /**
   * Constructs a ChecklistPlugin attribute.
   *
   * @param string $id
   *   The plugin ID.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $label
   *   (optional) The human-readable name of the plugin.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $description
   *   (optional) A brief description of the plugin.
   * @param string|null $category
   *   (optional) The category of the plugin.
   * @param class-string|null $deriver
   *   (optional) The deriver class.
   */
  public function __construct(
    public readonly string $id,
    public readonly ?TranslatableMarkup $label = NULL,
    public readonly ?TranslatableMarkup $description = NULL,
    public readonly ?string $category = NULL,
    public readonly ?string $deriver = NULL,
  ) {}

}
