<?php

namespace Drupal\vactory_core_plugin_attributes\Plugin\Vactory\OptionalModule;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\vactory_starter_kit\Attribute\VactoryOptionalModule;

/**
 * A plugin declared by attribute (PluginManagersAttributeDiscoveryTest).
 */
#[VactoryOptionalModule(id: 'attribute_test', label: new TranslatableMarkup('Attribute test'), type: 'module')]
class AttributePlugin {}
