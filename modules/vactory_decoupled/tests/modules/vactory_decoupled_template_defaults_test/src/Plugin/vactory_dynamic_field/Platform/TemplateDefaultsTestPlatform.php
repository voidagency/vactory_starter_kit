<?php

namespace Drupal\vactory_decoupled_template_defaults_test\Plugin\vactory_dynamic_field\Platform;

use Drupal\vactory_dynamic_field\VactoryDynamicFieldPluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Templates whose defaults differ from the saved value (Redmine #73181).
 *
 * @PlatformProvider(
 *   id = "vactory_decoupled_template_defaults_test",
 *   title = @Translation("Template defaults test")
 * )
 */
class TemplateDefaultsTestPlatform extends VactoryDynamicFieldPluginBase {

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $path = $container->get('extension.path.resolver')->getPath('module', 'vactory_decoupled_template_defaults_test');
    $instance->setWidgetsPath($path . '/widgets');
    return $instance;
  }

}
