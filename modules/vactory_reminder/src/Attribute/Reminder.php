<?php

namespace Drupal\vactory_reminder\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines a reminder plugin.
 *
 * Replaces the @Reminder annotation, deprecated by the core (annotations,
 * drupal:11.2.0; managers without attribute removed from drupal:12.0.0);
 * plugins declared by annotation are still discovered (Redmine #73149).
 *
 * @see \Drupal\vactory_reminder\Annotation\Reminder
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class Reminder extends Plugin {

  /**
   * Constructs a Reminder attribute.
   *
   * @param string $id
   *   The plugin ID.
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup|null $title
   *   (optional) The human-readable name of the reminder plugin.
   * @param class-string|null $deriver
   *   (optional) The deriver class.
   */
  public function __construct(
    public readonly string $id,
    public readonly string|TranslatableMarkup|null $title = NULL,
    public readonly ?string $deriver = NULL,
  ) {}

}
