<?php

namespace Drupal\vactory_core_plugin_attributes\Plugin\Reminder;

use Drupal\vactory_reminder\Attribute\Reminder;

/**
 * A plugin declared by attribute (PluginManagersAttributeDiscoveryTest).
 */
#[Reminder(id: 'attribute_test', title: 'Attribute test')]
class AttributePlugin {}
