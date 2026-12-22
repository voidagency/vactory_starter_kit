<?php

namespace Drupal\Tests\vactory_dynamic_field\Traits;

/**
 * Widgets of vactory_dynamic_field_preview_test on an existing site.
 *
 * The test module sits in tests/modules: not found on a site without
 * extension_discovery_scan_tests. Its widgets are copied, files included,
 * into the folder of vactory_dynamic_field_volatile, under their own
 * category, for the ExistingSite tests (Redmine #72725). Uses
 * VactoryExistingSiteBase::createVolatileDf(), which removes them after the
 * test.
 */
trait PreviewWidgetsFixtureTrait {

  /**
   * Category of the copied widgets, used by no other widget.
   *
   * @var string
   */
  protected static string $previewCategory = 'DF 72725 test';

  /**
   * Copies of the widgets: name of the copy => widget of the test module.
   *
   * Filled: screenshot.png, filled static.html.twig. Blank: screenshoot.png,
   * static.html.twig of spaces and new lines. Gif: screenshot.gif, empty
   * static.html.twig. Missing: neither screenshot nor static.html.twig.
   * Override: the filled widget, its screenshot set in the config
   * vactory_dynamic_field.screenshot_settings.
   *
   * @var string[]
   */
  protected static array $previewWidgets = [
    'df-72725-filled' => 'filled',
    'df-72725-blank' => 'blank',
    'df-72725-gif' => 'gif',
    'df-72725-missing' => 'missing',
    'df-72725-override' => 'filled',
  ];

  /**
   * URI set as the screenshot of the override widget.
   *
   * @var string
   */
  protected static string $overrideScreenshotUri = 'public://df-72725-override.png';

  /**
   * Whether the screenshot of the override widget was set in the config.
   *
   * @var bool
   */
  protected bool $previewScreenshotSet = FALSE;

  /**
   * Copies the widgets and sets the screenshot of the override widget.
   *
   * @return string[]
   *   Widget ids, keyed by the name of the copy.
   */
  protected function createPreviewWidgets(): array {
    $source = dirname(__DIR__, 2) . '/modules/vactory_dynamic_field_preview_test/widgets';
    $ids = [];
    foreach (static::$previewWidgets as $name => $widget) {
      $settings = \Drupal::service('serialization.yaml')->decode(file_get_contents("$source/$widget/settings.yml"));
      $settings['category'] = static::$previewCategory;
      $ids[$name] = $this->createVolatileDf($settings, $name);
      $target = \Drupal::service('file_system')->realpath("private://volatile-df/$name");
      foreach (['screenshot.png', 'screenshoot.png', 'screenshot.gif', 'static.html.twig'] as $file) {
        if (is_file("$source/$widget/$file")) {
          copy("$source/$widget/$file", "$target/$file");
        }
      }
    }
    \Drupal::configFactory()->getEditable('vactory_dynamic_field.screenshot_settings')
      ->set($ids['df-72725-override'], ['fid' => 0, 'uri' => static::$overrideScreenshotUri])
      ->save();
    $this->previewScreenshotSet = TRUE;
    return $ids;
  }

  /**
   * Removes the screenshot of the override widget from the config.
   */
  protected function removePreviewScreenshot(): void {
    if ($this->previewScreenshotSet) {
      \Drupal::configFactory()->getEditable('vactory_dynamic_field.screenshot_settings')
        ->clear('vactory_dynamic_field_volatile:df-72725-override')
        ->save();
      $this->previewScreenshotSet = FALSE;
    }
  }

  /**
   * Relative path of a file of a copied widget, as the platform sees it.
   */
  protected static function volatilePath(string $name, string $file): string {
    $directory = \Drupal::service('vactory_dynamic_field.vactory_provider_manager')
      ->getWidgetsPath("vactory_dynamic_field_volatile:$name");
    return "$directory/$name/$file";
  }

}
