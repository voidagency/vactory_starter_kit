<?php

namespace Drupal\vactory_core_plugin_attributes\Plugin\Checklist;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\vactory_checklist\Attribute\ChecklistPlugin;

/**
 * A plugin declared by attribute (PluginManagersAttributeDiscoveryTest).
 */
#[ChecklistPlugin(id: 'attribute_test', label: new TranslatableMarkup('Attribute test'), category: 'test')]
class AttributePlugin {}
