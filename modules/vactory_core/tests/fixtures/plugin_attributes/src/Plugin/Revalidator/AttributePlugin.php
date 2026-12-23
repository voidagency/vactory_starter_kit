<?php

namespace Drupal\vactory_core_plugin_attributes\Plugin\Revalidator;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\vactory_decoupled_revalidator\Attribute\Revalidator;

/**
 * A plugin declared by attribute (PluginManagersAttributeDiscoveryTest).
 */
#[Revalidator(id: 'attribute_test', label: new TranslatableMarkup('Attribute test'))]
class AttributePlugin {}
