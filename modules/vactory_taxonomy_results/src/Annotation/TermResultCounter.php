<?php

namespace Drupal\vactory_taxonomy_results\Annotation;

use Drupal\Component\Annotation\Plugin;

/**
 * Defines Term Result Counter annotation object.
 *
 * Still read, as the core still reads annotations; new plugins use the
 * attribute \Drupal\vactory_taxonomy_results\Attribute\TermResultCounter.
 *
 * @see \Drupal\vactory_taxonomy_results\Attribute\TermResultCounter
 *
 * @Annotation
 */
class TermResultCounter extends Plugin {

  /**
   * The plugin ID.
   *
   * @var string
   */
  public $id;

}
