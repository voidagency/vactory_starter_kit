<?php

namespace Drupal\vactory_decoupled_revalidator\Annotation;

use Drupal\Component\Annotation\Plugin;

/**
 * Defines revalidator annotation object.
 *
 * Still read, as the core still reads annotations; new plugins use the
 * attribute \Drupal\vactory_decoupled_revalidator\Attribute\Revalidator.
 *
 * @see \Drupal\vactory_decoupled_revalidator\Attribute\Revalidator
 *
 * @Annotation
 */
class Revalidator extends Plugin {

  /**
   * The plugin ID.
   *
   * @var string
   */
  public $id;

  /**
   * The human-readable name of the plugin.
   *
   * @var \Drupal\Core\Annotation\Translation
   *
   * @ingroup plugin_translatable
   */
  public $label;

  /**
   * The description of the plugin.
   *
   * @var \Drupal\Core\Annotation\Translation
   *
   * @ingroup plugin_translatable
   */
  public $description;

}
