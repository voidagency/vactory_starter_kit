<?php

namespace Drupal\vactory_icon\Annotation;

use Drupal\Component\Annotation\Plugin;

/**
 * Defines a vactory icon provider annotation object.
 *
 * Still read, as the core still reads annotations; new plugins use the
 * attribute \Drupal\vactory_icon\Attribute\VactoryIconProvider.
 *
 * @see \Drupal\vactory_icon\Attribute\VactoryIconProvider
 *
 * @Annotation
 */
class VactoryIconProvider extends Plugin {

  /**
   * The plugin ID.
   *
   * @var string
   */
  public $id;

  /**
   * The provider translatable description.
   *
   * @var \Drupal\Core\Annotation\Translation
   *
   * @ingroup plugin_translatable
   */
  public $description;

}
