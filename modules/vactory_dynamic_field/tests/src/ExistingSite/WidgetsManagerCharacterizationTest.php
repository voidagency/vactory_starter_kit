<?php

namespace Drupal\Tests\vactory_dynamic_field\ExistingSite;

use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\Tests\vactory_dynamic_field\Traits\PreviewWidgetsFixtureTrait;

// The CI bootstrap does not register module test namespaces.
require_once __DIR__ . '/../Traits/PreviewWidgetsFixtureTrait.php';

/**
 * What WidgetsManager returns for a widget, by each of its readers.
 *
 * Characterization (Redmine #72725): getWidgetsList(), getModalWidgetsList()
 * and loadSettings() read the settings.yml of a widget, its screenshot and
 * its static.html.twig, each with its own copy of the code before #72725, one
 * shared method since. Called on the service of the site, as the modal, the
 * demo pages, the live mode endpoints and JSON:API do. Widgets: see
 * PreviewWidgetsFixtureTrait.
 *
 * @group vactory_dynamic_field
 */
class WidgetsManagerCharacterizationTest extends VactoryExistingSiteBase {

  use PreviewWidgetsFixtureTrait;

  /**
   * Platform of the copied widgets.
   */
  const PLATFORM = 'vactory_dynamic_field_volatile';

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = ['vactory_dynamic_field'];

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->removePreviewScreenshot();
    parent::tearDown();
  }

  /**
   * Keys, uuid, name, screenshot and static of each widget, by reader.
   */
  public function testWidgetSettingsByReader(): void {
    $ids = $this->createPreviewWidgets();
    $manager = \Drupal::service('vactory_dynamic_field.vactory_provider_manager');
    $list = $manager->getWidgetsList();
    $modal = $manager->getModalWidgetsList([]);

    $this->assertArrayHasKey(self::PLATFORM, $list);
    $this->assertArrayHasKey(static::$previewCategory, $modal);
    $this->assertEqualsCanonicalizing(array_values($ids), array_keys($modal[static::$previewCategory]));

    // The modal list numbers the widgets of a category from 1.
    $numbers = [];
    foreach ($modal[static::$previewCategory] as $id => $data) {
      $this->assertMatchesRegularExpression('/^(\d+) - Preview test \w+$/', $data['name'], $id);
      $numbers[] = (int) $data['name'];
    }
    sort($numbers);
    $this->assertSame(range(1, count($ids)), $numbers);

    foreach ($ids as $name => $id) {
      $expected = $this->expectedSettings($name, $id);
      $readers = [
        'getWidgetsList' => $list[self::PLATFORM][$id] ?? NULL,
        'getModalWidgetsList' => $modal[static::$previewCategory][$id] ?? NULL,
        'loadSettings' => $manager->loadSettings($id),
      ];
      foreach ($readers as $reader => $data) {
        $this->assertIsArray($data, "$reader $name");
        $this->assertSame($expected['keys'][$reader], array_keys($data), "$reader $name: keys");
        $this->assertSame($id, $data['uuid'], "$reader $name: uuid");
        $this->assertSame($expected['screenshot'][$reader], $data['screenshot'], "$reader $name: screenshot");
        $this->assertSame($expected['static_widget'], $data['static_widget'], "$reader $name: static_widget");
        $this->assertSame(static::$previewCategory, $data['category'], "$reader $name: category");
        $this->assertTrue($data['enabled'], "$reader $name: enabled");
        $this->assertSame(['title' => ['type' => 'text', 'label' => 'Title']], $data['fields'], "$reader $name: fields");
        if ($reader !== 'getModalWidgetsList') {
          $this->assertSame('Preview test ' . static::$previewWidgets[$name], $data['name'], "$reader $name: name");
        }
      }
    }
  }

  /**
   * A widget not found gives an empty array, as before.
   */
  public function testUnknownWidget(): void {
    $manager = \Drupal::service('vactory_dynamic_field.vactory_provider_manager');
    $this->assertSame([], $manager->loadSettings(self::PLATFORM . ':df-72725-none'));
    $this->assertSame([], $manager->loadSettings('vactory_dynamic_field_none:filled'));
  }

  /**
   * Expected keys, screenshot and static of a copied widget.
   */
  protected function expectedSettings(string $name, string $id): array {
    $generator = \Drupal::service('file_url_generator');
    $screenshots = [
      'df-72725-filled' => 'screenshot.png',
      'df-72725-blank' => 'screenshoot.png',
      'df-72725-gif' => 'screenshot.gif',
      'df-72725-override' => 'screenshot.png',
    ];
    $file = isset($screenshots[$name]) ? $generator->generateAbsoluteString(static::volatilePath($name, $screenshots[$name])) : FALSE;
    // The lists take the screenshot set in the config; loadSettings() does
    // not read the config.
    $listed = $name === 'df-72725-override' ? $generator->generateAbsoluteString(static::$overrideScreenshotUri) : $file;

    $settings = ['name', 'multiple', 'category', 'enabled', 'fields'];
    return [
      'keys' => [
        'getWidgetsList' => [...$settings, 'uuid', 'screenshot', 'static_widget'],
        'getModalWidgetsList' => [...$settings, 'uuid', 'screenshot', 'static_widget'],
        'loadSettings' => [...$settings, 'screenshot', 'static_widget', 'uuid'],
      ],
      'screenshot' => [
        'getWidgetsList' => $listed,
        'getModalWidgetsList' => $listed,
        'loadSettings' => $file,
      ],
      'static_widget' => $this->expectedStatic($name),
    ];
  }

  /**
   * Expected static_widget of a copied widget.
   *
   * The path of a static.html.twig with content, FALSE without one. Before
   * #72725, an empty (gif) or blank static.html.twig gave its path too.
   */
  protected function expectedStatic(string $name): string|false {
    return match ($name) {
      'df-72725-filled', 'df-72725-override' => static::volatilePath($name, 'static.html.twig'),
      'df-72725-blank', 'df-72725-gif' => static::volatilePath($name, 'static.html.twig'),
      default => FALSE,
    };
  }

}
