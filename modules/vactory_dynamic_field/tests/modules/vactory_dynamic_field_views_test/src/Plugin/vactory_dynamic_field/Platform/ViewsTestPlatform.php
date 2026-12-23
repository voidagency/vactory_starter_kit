<?php

namespace Drupal\vactory_dynamic_field_views_test\Plugin\vactory_dynamic_field\Platform;

use Drupal\vactory_dynamic_field\VactoryDynamicFieldPluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Widget with a dynamic_views field (Redmine #73181).
 *
 * @PlatformProvider(
 *   id = "vactory_dynamic_field_views_test",
 *   title = @Translation("Dynamic Field views test")
 * )
 */
class ViewsTestPlatform extends VactoryDynamicFieldPluginBase {

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $path = $container->get('extension.path.resolver')->getPath('module', 'vactory_dynamic_field_views_test');
    $instance->setWidgetsPath($path . '/widgets');
    return $instance;
  }

}
