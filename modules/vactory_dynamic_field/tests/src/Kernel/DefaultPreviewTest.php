<?php

namespace Drupal\Tests\vactory_dynamic_field\Kernel;

use Drupal\Core\Render\RenderContext;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use Drupal\vactory_dynamic_field\Controller\StaticWidgetsListController;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Default preview of a widget without static.html.twig (Redmine #72725).
 *
 * With "Auto populate", the Dynamic Field renders the static.html.twig of its
 * widget. A widget without it, or with an empty (or blank) one, rendered the
 * "Static template doesn't exist" alert, or nothing. It renders a default
 * preview: the name of the widget and a "Static template to adapt" badge. A
 * filled static.html.twig is rendered as before. The demo pages of the
 * templates (/vactory/templates/…) show the same preview.
 *
 * Widgets of vactory_dynamic_field_preview_test: missing (no static), blank
 * (whitespace only) and filled.
 *
 * @group vactory_dynamic_field
 */
#[RunTestsInSeparateProcesses]
class DefaultPreviewTest extends KernelTestBase {

  use DeclaredDependenciesTrait;

  /**
   * The platform of the test widgets.
   */
  const PLATFORM = 'vactory_dynamic_field_preview_test';

  /**
   * The badge of the default preview.
   */
  const BADGE = 'Static template to adapt';

  /**
   * The alert shown before #72725.
   */
  const ALERT = "Static template doesn't exist";

  /**
   * The content of the filled static.html.twig.
   */
  const FILLED = 'Static demo of the filled widget';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpProfileSite();
    $this->installWithDependencies([
      'vactory_dynamic_field',
      'vactory_dynamic_field_preview_test',
      'entity_test',
    ]);
    $this->installEntitySchema('entity_test');
    FieldStorageConfig::create([
      'field_name' => 'field_df',
      'entity_type' => 'entity_test',
      'type' => 'field_wysiwyg_dynamic',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_df',
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
    ])->save();
  }

  /**
   * Widgets without a filled static.html.twig, by case.
   */
  public static function previewProvider(): array {
    return [
      'no static.html.twig' => ['missing'],
      'blank static.html.twig' => ['blank'],
    ];
  }

  /**
   * The auto-populated field shows the name of the widget and the badge.
   *
   * @dataProvider previewProvider
   */
  public function testAutoPopulateShowsDefaultPreview(string $widget): void {
    $html = $this->renderAutoPopulated($widget);
    $this->assertStringContainsString('Preview test ' . $widget, $html);
    $this->assertStringContainsString(self::BADGE, $html);
    $this->assertStringNotContainsString(self::ALERT, $html);
  }

  /**
   * A filled static.html.twig is rendered, without the default preview.
   */
  public function testAutoPopulateRendersFilledStatic(): void {
    $html = $this->renderAutoPopulated('filled');
    $this->assertStringContainsString(self::FILLED, $html);
    $this->assertStringNotContainsString(self::BADGE, $html);
  }

  /**
   * The demo page of one widget shows the default preview, or the static.
   */
  public function testDemoDetailPage(): void {
    $controller = StaticWidgetsListController::create($this->container);
    $missing = $this->renderHtml($controller->widgetView(self::PLATFORM . ':missing'));
    $this->assertStringContainsString(self::BADGE, $missing);
    $this->assertStringNotContainsString('Template non disponible', $missing);
    $blank = $this->renderHtml($controller->widgetView(self::PLATFORM . ':blank'));
    $this->assertStringContainsString(self::BADGE, $blank);
    $filled = $this->renderHtml($controller->widgetView(self::PLATFORM . ':filled'));
    $this->assertStringContainsString(self::FILLED, $filled);
    $this->assertStringNotContainsString(self::BADGE, $filled);
  }

  /**
   * The demo list of the templates shows the default preview, both layouts.
   */
  public function testDemoListPages(): void {
    $controller = StaticWidgetsListController::create($this->container);
    foreach (['default', 'preview'] as $layout) {
      $this->container->get('request_stack')->getCurrentRequest()->query->set('layout', $layout);
      $html = $this->renderHtml($controller->widgetsList('Content'));
      $this->assertStringContainsString('Preview test missing', $html, $layout);
      $this->assertStringContainsString(self::BADGE, $html, $layout);
      $this->assertStringNotContainsString('Template non disponible', $html, $layout);
    }
  }

  /**
   * The lists of widgets read screenshots and statics as before.
   *
   * Screenshot: screenshot.png, else screenshoot.png, else
   * screenshot.gif, else FALSE. Same values from getWidgetsList(),
   * getModalWidgetsList() and loadSettings().
   */
  public function testWidgetListsScreenshotAndStatic(): void {
    $manager = $this->container->get('vactory_dynamic_field.vactory_provider_manager');
    $lists = [
      'getWidgetsList' => $manager->getWidgetsList()[self::PLATFORM],
      'getModalWidgetsList' => $manager->getModalWidgetsList([self::PLATFORM => self::PLATFORM])['Content'],
    ];
    $expected = [
      'missing' => [FALSE, FALSE],
      'blank' => ['/blank/screenshoot.png', FALSE],
      'filled' => ['/filled/screenshot.png', '/filled/static.html.twig'],
    ];
    foreach ($expected as $widget => [$screenshot, $static]) {
      $uuid = self::PLATFORM . ':' . $widget;
      $widgets = $lists + ['loadSettings' => [$uuid => $manager->loadSettings($uuid)]];
      foreach ($widgets as $source => $list) {
        $data = $list[$uuid];
        $message = "$source $widget";
        $this->assertSame($uuid, $data['uuid'], $message);
        if ($screenshot === FALSE) {
          $this->assertFalse($data['screenshot'], $message);
        }
        else {
          $this->assertStringEndsWith($screenshot, $data['screenshot'], $message);
        }
        if ($static === FALSE) {
          $this->assertFalse($data['static_widget'], $message);
        }
        else {
          $this->assertStringEndsWith($static, $data['static_widget'], $message);
        }
      }
    }
  }

  /**
   * The modal list drops the excluded widgets and numbers the names.
   *
   * Characterization of getModalWidgetsList(), split in methods for the
   * cognitive complexity (Sonar php:S3776, PR #1228). The widgets are listed
   * by category, numbered in each category. The number goes on after an
   * excluded widget: it counts the widgets read, not those listed. The
   * expected lists derive from the widgets read, so that a widget added to the
   * test module does not break the test (Redmine #73020).
   */
  public function testModalListExcludesAndNumbers(): void {
    $manager = $this->container->get('vactory_dynamic_field.vactory_provider_manager');
    $read = $manager->getWidgetsList()[self::PLATFORM];
    // The first Content widget read is excluded: the order of the files
    // depends on the filesystem, and a widget must come after the excluded
    // one for the numbering to show.
    $content = array_keys(array_filter($read, fn(array $data) => $data['category'] === 'Content'));
    $this->assertGreaterThan(1, count($content));
    $excluded = $content[0];
    $this->config('vactory_dynamic_field.settings')
      ->set('excluded_widgets', self::PLATFORM . ":\n  settings:\n    widgets:\n      - " . substr($excluded, strlen(self::PLATFORM) + 1) . "\n")
      ->save();
    $modal = $manager->getModalWidgetsList([self::PLATFORM => self::PLATFORM]);

    $expected = [];
    $position = [];
    foreach ($read as $uuid => $data) {
      $category = $data['category'];
      $position[$category] = ($position[$category] ?? 0) + 1;
      if ($uuid !== $excluded) {
        $expected[$category][$uuid] = $position[$category] . ' - ' . $data['name'];
      }
    }

    $listed = array_map(fn(array $items) => array_map(fn(array $data) => $data['name'], $items), $modal);
    ksort($expected);
    ksort($listed);
    $this->assertSame($expected, $listed);
  }

  /**
   * Renders the field of an entity holding the auto-populated widget.
   */
  protected function renderAutoPopulated(string $widget): string {
    $entity = EntityTest::create([
      'field_df' => [
        'widget_id' => self::PLATFORM . ':' . $widget,
        // The value saved by the modal with "Auto populate" (ModalForm).
        'widget_data' => json_encode(['auto-populate' => TRUE]),
      ],
    ]);
    $entity->save();
    return $this->renderHtml($entity->get('field_df')->view([
      'type' => 'field_wysiwyg_dynamic_formatter',
    ]));
  }

  /**
   * Renders a render array to HTML.
   */
  protected function renderHtml(array $build): string {
    $renderer = $this->container->get('renderer');
    return (string) $renderer->executeInRenderContext(new RenderContext(), static fn() => $renderer->render($build));
  }

}
