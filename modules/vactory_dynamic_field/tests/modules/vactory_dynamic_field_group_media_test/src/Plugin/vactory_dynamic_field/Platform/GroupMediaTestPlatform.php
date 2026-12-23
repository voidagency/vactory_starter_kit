<?php

namespace Drupal\vactory_dynamic_field_group_media_test\Plugin\vactory_dynamic_field\Platform;

use Drupal\vactory_dynamic_field\VactoryDynamicFieldPluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Widgets with media in groups, for the tests of the modal (Redmine #73155).
 *
 * @PlatformProvider(
 *   id = "vactory_dynamic_field_group_media_test",
 *   title = @Translation("Dynamic Field group media test")
 * )
 */
class GroupMediaTestPlatform extends VactoryDynamicFieldPluginBase {

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $path = $container->get('extension.path.resolver')->getPath('module', 'vactory_dynamic_field_group_media_test');
    $instance->setWidgetsPath($path . '/widgets');
    return $instance;
  }

}
