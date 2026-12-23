<?php

namespace Drupal\vactory_whatsapp\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines a WhatsApp webhook callback plugin.
 *
 * Replaces the @WhatsappWebhookCallback annotation, deprecated by the core
 * (annotations, drupal:11.2.0; managers without attribute removed from
 * drupal:12.0.0); plugins declared by annotation are still discovered (Redmine
 * #73149).
 *
 * @see \Drupal\vactory_whatsapp\Annotation\WhatsappWebhookCallback
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class WhatsappWebhookCallback extends Plugin {

  /**
   * Constructs a WhatsappWebhookCallback attribute.
   *
   * @param string $id
   *   The plugin ID.
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup|null $label
   *   (optional) The plugin label.
   * @param array $fields
   *   (optional) The concerned WhatsApp fields (messages, account_update...).
   * @param class-string|null $deriver
   *   (optional) The deriver class.
   */
  public function __construct(
    public readonly string $id,
    public readonly string|TranslatableMarkup|null $label = NULL,
    public readonly array $fields = [],
    public readonly ?string $deriver = NULL,
  ) {}

}
