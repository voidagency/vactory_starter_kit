<?php

namespace Drupal\vactory_core_plugin_attributes\Plugin\vactory_dynamic_field\Platform;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\vactory_dynamic_field\Attribute\PlatformProvider;

/**
 * A plugin declared by attribute (PluginManagersAttributeDiscoveryTest).
 */
#[PlatformProvider(id: 'attribute_test', title: new TranslatableMarkup('Attribute test'))]
class AttributePlugin {}
