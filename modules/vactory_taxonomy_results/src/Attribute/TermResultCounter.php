<?php

namespace Drupal\vactory_taxonomy_results\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;

/**
 * Defines a term result counter plugin.
 *
 * Replaces the @TermResultCounter annotation, deprecated by the core
 * (annotations, drupal:11.2.0; managers without attribute removed from
 * drupal:12.0.0); plugins declared by annotation are still discovered (Redmine
 * #73149).
 *
 * @see \Drupal\vactory_taxonomy_results\Annotation\TermResultCounter
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class TermResultCounter extends Plugin {

  /**
   * Constructs a TermResultCounter attribute.
   *
   * @param string $id
   *   The plugin ID.
   * @param class-string|null $deriver
   *   (optional) The deriver class.
   */
  public function __construct(
    public readonly string $id,
    public readonly ?string $deriver = NULL,
  ) {}

}
