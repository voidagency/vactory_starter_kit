<?php

namespace Drupal\vactory_multivers_test\Plugin\vactory_dynamic_field\Platform;

use Drupal\vactory_dynamic_field\VactoryDynamicFieldPluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The widgets of the tests of vactory_multivers.
 *
 * @PlatformProvider(
 *   id = "vactory_multivers_test",
 *   title = @Translation("Multivers test")
 * )
 */
class MultiversTestPlatform extends VactoryDynamicFieldPluginBase {

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->setWidgetsPath(dirname(__DIR__, 4) . '/widgets');
    return $instance;
  }

}
