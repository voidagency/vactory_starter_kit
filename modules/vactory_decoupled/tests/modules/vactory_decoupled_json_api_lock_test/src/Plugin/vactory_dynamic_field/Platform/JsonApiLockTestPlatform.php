<?php

namespace Drupal\vactory_decoupled_json_api_lock_test\Plugin\vactory_dynamic_field\Platform;

use Drupal\vactory_dynamic_field\VactoryDynamicFieldPluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Widgets of the tests of Redmine #73134.
 *
 * @PlatformProvider(
 *   id = "vactory_decoupled_json_api_lock_test",
 *   title = @Translation("JSON:API collection lock test")
 * )
 */
class JsonApiLockTestPlatform extends VactoryDynamicFieldPluginBase {

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $path = $container->get('extension.path.resolver')->getPath('module', 'vactory_decoupled_json_api_lock_test');
    $instance->setWidgetsPath($path . '/widgets');
    return $instance;
  }

}
