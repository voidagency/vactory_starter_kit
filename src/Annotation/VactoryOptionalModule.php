<?php

namespace Drupal\vactory_starter_kit\Annotation;

use Drupal\Component\Annotation\Plugin;

/**
 * Defines an optional module annotation object.
 *
 * Still read, as the core still reads annotations; new plugins use the
 * attribute \Drupal\vactory_starter_kit\Attribute\VactoryOptionalModule.
 *
 * @see \Drupal\vactory_starter_kit\Attribute\VactoryOptionalModule
 *
 * @Annotation
 */
class VactoryOptionalModule extends Plugin {

  /**
   * The plugin ID.
   *
   * @var string
   */
  public $id;

  /**
   * The human-readable name of the widget.
   *
   * @var \Drupal\Core\Annotation\Translation
   * @ingroup plugin_translatable
   */
  public $label;

  /**
   * The human-readable name of the widget.
   *
   * @var \Drupal\Core\Annotation\Translation
   * @ingroup plugin_translatable
   */
  public $type;

  /**
   * The weight of the plugin in relation to other plugins.
   *
   * @var int
   */
  public $weight;

}
