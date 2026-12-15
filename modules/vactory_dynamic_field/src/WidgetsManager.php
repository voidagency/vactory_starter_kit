<?php

namespace Drupal\vactory_dynamic_field;

use Drupal\Component\Plugin\Mapper\MapperInterface;
use Drupal\Component\Serialization\Exception\InvalidDataTypeException;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Logger\LoggerChannelFactory;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\Component\Serialization\Yaml;
use Symfony\Component\Finder\Finder;

/**
 * Gathers the provider plugins.
 */
class WidgetsManager extends DefaultPluginManager implements WidgetsManagerInterface, MapperInterface {

  /**
   * File url generator service.
   *
   * @var \Drupal\Core\File\FileUrlGeneratorInterface
   */
  protected $fileUrlGenerator;

  /**
   * Logger service.
   *
   * @var \Drupal\Core\Logger\LoggerChannelFactory
   */
  protected $logger;

  /**
   * Config factory service.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * {@inheritdoc}
   */
  public function __construct(
    \Traversable $namespaces,
    CacheBackendInterface $cache_backend,
    ModuleHandlerInterface $module_handler,
    FileUrlGeneratorInterface $fileUrlGenerator,
    LoggerChannelFactory $logger,
    ConfigFactoryInterface $configFactory,
  ) {
    parent::__construct('Plugin/vactory_dynamic_field/Platform', $namespaces, $module_handler,
      'Drupal\vactory_dynamic_field\VactoryDynamicFieldPluginInterface',
      'Drupal\vactory_dynamic_field\Annotation\PlatformProvider'
    );
    $this->alterInfo('vactory_dynamic_field_info');
    $this->fileUrlGenerator = $fileUrlGenerator;
    $this->logger = $logger;
    $this->configFactory = $configFactory;
  }

  /**
   * {@inheritdoc}
   */
  protected function getPluginsList() {
    $options = [];
    $definitions = $this->getDefinitions();
    foreach ($definitions as $id => $definition) {
      $plugin = $this->createInstance($id);
      $options[$definition['id']] = $plugin;
    }
    return $options;
  }

  /**
   * {@inheritdoc}
   */
  public function loadWidgetById($uuid) {
    $widget = $this->loadSettings($uuid);

    return $widget;
  }

  /**
   * {@inheritdoc}
   */
  public function getWidgetsList() {
    // @todo refactor with getModalWidgetsList().
    // @todo cache.
    $widgets = [];
    $plugins = $this->getPluginsList();

    foreach ($plugins as $platform_id => $platform) {
      $widgets[$platform_id] = [];
    }

    $file_url_generator = $this->fileUrlGenerator;
    foreach ($plugins as $platform_id => $platform) {
      $widget_path = $platform->getWidgetsPath();
      $finder = new Finder();

      // Find settings.yml files.
      $finder->depth('== 1')
        ->files()
        ->name('settings.yml')
        ->in($widget_path);

      // Load settings.yml files.
      foreach ($finder as $file) {
        $widget_id = $file->getRelativePath();
        $settings_file_path = $file->getRealPath();
        $contents = $file->getContents();
        $screenshot_path = $file->getPath() . '/screenshot.png';
        $screenshot_path_fallback = $file->getPath() . '/screenshoot.png';
        $screenshot_url_gif = $file->getPath() . '/screenshot.gif';

        // Decode YAML file.
        try {
          $data = Yaml::decode($contents) ?: [];
        }
        catch (InvalidDataTypeException $e) {
          throw new \Exception("The $settings_file_path contains invalid YAML", 0, $e);
        }

        // Add widget id.
        $data['uuid'] = $platform_id . ':' . $widget_id;

        // Add screenshoot.
        $data['screenshot'] = FALSE;
        if (file_exists($screenshot_path)) {
          $data['screenshot'] = $file_url_generator->generateAbsoluteString($screenshot_path);
        }
        elseif (file_exists($screenshot_path_fallback)) {
          $data['screenshot'] = $file_url_generator->generateAbsoluteString($screenshot_path_fallback);
        }
        elseif (file_exists($screenshot_url_gif)) {
          $data['screenshot'] = $file_url_generator->generateAbsoluteString($screenshot_url_gif);
        }

        $screenshot_config = $this->configFactory->getEditable('vactory_dynamic_field.screenshot_settings')->get($data['uuid']);
        if ($screenshot_config) {
          $data['screenshot'] = $file_url_generator->generateAbsoluteString($screenshot_config['uri']);
        }

        // Add static widget - demo content.
        $data['static_widget'] = static::staticTemplatePath($file->getPath());

        // Keep only enabled widgets.
        if (isset($data['enabled']) && $data['enabled'] === TRUE) {
          $widgets[$platform_id][$data['uuid']] = $data;
        }
      }
    }

    return $widgets;
  }

  /**
   * {@inheritdoc}
   */
  public function getModalWidgetsList($allowedProviders = []) {
    // @todo cache.
    $widgets = [];
    $plugins = $this->getPluginsList();

    $file_url_generator = $this->fileUrlGenerator;
    foreach ($plugins as $platform_id => $platform) {

      // Add only widgets from allowed providers.
      if (!empty($allowedProviders) && !array_key_exists($platform_id, $allowedProviders)) {
        continue;
      }

      $widget_path = $platform->getWidgetsPath();
      $finder = new Finder();

      // Find settings.yml files.
      $finder->depth('== 1')
        ->files()
        ->name('settings.yml')
        ->in($widget_path);

      // Load settings.yml files.
      foreach ($finder as $file) {
        $widget_id = $file->getRelativePath();
        $settings_file_path = $file->getRealPath();
        $contents = $file->getContents();
        $screenshot_path = $file->getPath() . '/screenshot.png';
        $screenshot_path_fallback = $file->getPath() . '/screenshoot.png';
        $screenshot_url_gif = $file->getPath() . '/screenshot.gif';

        // Decode YAML file.
        try {
          $data = Yaml::decode($contents) ?: [];
        }
        catch (InvalidDataTypeException $e) {
          throw new \Exception("The $settings_file_path contains invalid YAML", 0, $e);
        }

        // Add widget id.
        $data['uuid'] = $platform_id . ':' . $widget_id;

        // Add screenshoot.
        $data['screenshot'] = FALSE;
        if (file_exists($screenshot_path)) {
          $data['screenshot'] = $file_url_generator->generateAbsoluteString($screenshot_path);
        }
        elseif (file_exists($screenshot_path_fallback)) {
          $data['screenshot'] = $file_url_generator->generateAbsoluteString($screenshot_path_fallback);
        }
        elseif (file_exists($screenshot_url_gif)) {
          $data['screenshot'] = $file_url_generator->generateAbsoluteString($screenshot_url_gif);
        }

        $screenshot_config = $this->configFactory->getEditable('vactory_dynamic_field.screenshot_settings')->get($data['uuid']);
        if ($screenshot_config) {
          $data['screenshot'] = $file_url_generator->generateAbsoluteString($screenshot_config['uri']);
        }

        // Add static widget - demo content.
        $data['static_widget'] = static::staticTemplatePath($file->getPath());

        // Keep only enabled widgets.
        if (isset($data['enabled']) && $data['enabled'] === TRUE) {
          $widgets[$data['category']][$data['uuid']] = $data;
        }
      }
    }

    $disabled_widgets = $this->getDisabledWidgets();

    $widgets_alter = $widgets;
    unset($widgets_alter['Froala']);
    unset($widgets_alter['Content']);
    $widgets['Content'] = $widgets['Content'] ?? [];
    $widgets_alter['Content'] = isset($widgets['Froala']) && is_array($widgets['Froala']) ? array_merge($widgets['Content'], $widgets['Froala']) : $widgets['Content'];

    foreach ($widgets_alter as $catgeory => &$items) {
      $id = 1;
      if (is_array($items) || is_object($items)) {
        foreach ($items as $key => &$item) {
          $this->removeDisabledWidgetFromWidgetResults($items, $key, $disabled_widgets);
          $old_name = $item['name'];
          $new_name = preg_replace('/([0-9]+) - /', '', $old_name);

          $item['name'] = $id . ' - ' . $new_name;
          $id++;
        }
      }
    }

    return $widgets_alter;
  }

  /**
   * Returns the static.html.twig of a widget, if it has content.
   *
   * A missing, empty or blank static.html.twig gives FALSE: the widget then
   * shows its default preview, its name and a "Static template to adapt"
   * badge (Redmine #72725).
   *
   * @param string $widget_dir
   *   The folder of the widget.
   *
   * @return string|false
   *   The path of the static.html.twig, or FALSE.
   */
  public static function staticTemplatePath(string $widget_dir): string|false {
    $path = $widget_dir . '/static.html.twig';
    return is_file($path) && trim((string) file_get_contents($path)) !== '' ? $path : FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function loadSettings($uuid) {
    [$plugin_id, $id] = explode(':', (string) $uuid, 2) + ['', ''];
    // The widget of a platform whose module is not enabled, or a widget
    // folder removed from its module: the field renders nothing, and the page
    // does not break.
    $widget_path = $this->hasDefinition($plugin_id) ? $this->createInstance($plugin_id)->getWidgetsPath() : NULL;
    $settings_path = $widget_path . '/' . $id . '/settings.yml';
    if ($widget_path === NULL || $id === '' || !is_file($settings_path)) {
      $this->logger->get('vactory_dynamic_field')
        ->error('Dynamic field widget @widget not found: no platform plugin or no settings.yml (module not enabled?). The field renders nothing.', ['@widget' => $uuid]);
      return [];
    }
    $screenshot_url = $widget_path . '/' . $id . '/screenshot.png';
    $screenshot_url_fallback = $widget_path . '/' . $id . '/screenshoot.png';
    $screenshot_url_gif = $widget_path . '/' . $id . '/screenshot.gif';

    $file_url_generator = $this->fileUrlGenerator;
    try {
      $data = Yaml::decode(file_get_contents($settings_path)) ?: [];
    }
    catch (InvalidDataTypeException $e) {
      $this->logger->get('vactory_dynamic_field')
        ->notice("The $settings_path contains invalid YAML: " . $e->getMessage());
      return [];
    }

    // Add screenshoot.
    $data['screenshot'] = FALSE;
    if (file_exists($screenshot_url)) {
      $data['screenshot'] = $file_url_generator->generateAbsoluteString($screenshot_url);
    }
    elseif (file_exists($screenshot_url_fallback)) {
      $data['screenshot'] = $file_url_generator->generateAbsoluteString($screenshot_url_fallback);
    }
    elseif (file_exists($screenshot_url_gif)) {
      $data['screenshot'] = $file_url_generator->generateAbsoluteString($screenshot_url_gif);
    }

    // Add static widget - demo content.
    $data['static_widget'] = static::staticTemplatePath($widget_path . '/' . $id);

    // Add widget id.
    $data['uuid'] = $uuid;

    return $data;
  }

  /**
   * {@inheritdoc}
   */
  public function getWidgetsPath($uuid) {
    [$plugin_id] = explode(':', $uuid);
    // A widget of a disabled module has no platform plugin: no path.
    return $this->hasDefinition($plugin_id) ? $this->createInstance($plugin_id)->getWidgetsPath() : NULL;
  }

  /**
   * Get Plugin provider it's module name.
   *
   * @param string $plugin_id
   *   Plugin ID Provider.
   *
   * @return array|null
   *   Plugin definition.
   */
  protected function getPluginProvider($plugin_id) {
    return $this->getDefinition($plugin_id);
  }

  /**
   * Get an options list suitable for form elements for provider selection.
   *
   * @return array
   *   An array of options keyed by plugin ID with label values.
   */
  public function getProvidersOptionList() {
    $options = [];
    foreach ($this->getDefinitions() as $definition) {
      $options[$definition['id']] = $definition['title'];
    }
    return $options;
  }

  /**
   * Get list of disabled widgets.
   */
  public function getDisabledWidgets() {
    $disabled_widgets = [];
    $excluded_widgets = $this->configFactory->get('vactory_dynamic_field.settings')->get('excluded_widgets') ?: '';
    // Decode YAML file.
    try {
      $data = Yaml::decode($excluded_widgets) ?: [];
      foreach ($data as $key => $dfs) {
        if (isset($dfs['settings'])) {
          $item = [];
          $item['disable_all'] = $dfs['settings']['disable_all'] ?? FALSE;
          if ($item['disable_all'] != TRUE && isset($dfs['settings']['widgets'])) {
            foreach ($dfs['settings']['widgets'] as $df) {
              $item['widgets'][] = $key . ':' . $df;
            }
          }
          else {
            $item['widgets'] = $key;
            if (isset($dfs['settings']['except'])) {
              foreach ($dfs['settings']['except'] as $df) {
                $item['except'][] = $key . ':' . $df;
              }
            }
          }
          array_push($disabled_widgets, $item);
        }
      }
    }
    catch (InvalidDataTypeException $e) {
      throw new \Exception("The exculded_widgets input contains invalid YAML", 0, $e);
    }
    return $disabled_widgets;
  }

  /**
   * Unset unused widgets from active widgets.
   */
  public function removeDisabledWidgetFromWidgetResults(&$widgets, $widget_key, $disabled_widgets) {
    if ($disabled_widgets != []) {
      foreach ($disabled_widgets as $widget) {
        if ($widget['disable_all']) {
          if (isset($widget['widgets']) && strpos($widget_key, $widget['widgets']) === 0) {
            if (isset($widget['except']) && in_array($widget_key, $widget['except'])) {
              continue;
            }
            unset($widgets[$widget_key]);
          }
        }
        else {
          if (isset($widget['widgets']) && $widget['widgets'] != []) {
            if (in_array($widget_key, $widget['widgets'])) {
              unset($widgets[$widget_key]);
            }
          }
        }
      }
    }
  }

}
