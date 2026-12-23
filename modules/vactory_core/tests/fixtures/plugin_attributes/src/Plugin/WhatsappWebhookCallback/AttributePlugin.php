<?php

namespace Drupal\vactory_core_plugin_attributes\Plugin\WhatsappWebhookCallback;

use Drupal\vactory_whatsapp\Attribute\WhatsappWebhookCallback;

/**
 * A plugin declared by attribute (PluginManagersAttributeDiscoveryTest).
 */
#[WhatsappWebhookCallback(id: 'attribute_test', label: 'Attribute test', fields: ['messages'])]
class AttributePlugin {}
