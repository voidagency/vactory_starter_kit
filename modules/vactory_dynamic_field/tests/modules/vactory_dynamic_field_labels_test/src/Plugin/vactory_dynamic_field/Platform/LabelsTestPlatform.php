<?php

namespace Drupal\vactory_dynamic_field_labels_test\Plugin\vactory_dynamic_field\Platform;

use Drupal\vactory_dynamic_field\VactoryDynamicFieldPluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A widget with fields without label, for the tests of the modal (#73146).
 *
 * @PlatformProvider(
 *   id = "vactory_dynamic_field_labels_test",
 *   title = @Translation("Dynamic Field labels test")
 * )
 */
class LabelsTestPlatform extends VactoryDynamicFieldPluginBase {

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $path = $container->get('extension.path.resolver')->getPath('module', 'vactory_dynamic_field_labels_test');
    $instance->setWidgetsPath($path . '/widgets');
    return $instance;
  }

}
