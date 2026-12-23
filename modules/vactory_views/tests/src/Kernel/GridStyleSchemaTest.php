<?php

namespace Drupal\Tests\vactory_views\Kernel;

use Drupal\Core\Config\Schema\SchemaCheckTrait;
use Drupal\Core\Serialization\Yaml;
use Drupal\KernelTests\KernelTestBase;
use Drupal\views\Entity\View;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The options of the vactory_views_grid style follow their config schema.
 *
 * The style had no schema (Redmine #72224): its options (xs, sm, md, lg,
 * wrapper_class_custom, row_class_default, row_class_custom) were not
 * validated, and their strings not translatable. Kernel tests check the
 * config schema strictly when a view is saved.
 *
 * @group vactory_views
 */
#[RunTestsInSeparateProcesses]
class GridStyleSchemaTest extends KernelTestBase {

  use SchemaCheckTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'views',
    'better_exposed_filters',
    'vactory_views',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installConfig(['node', 'views']);
  }

  /**
   * A view saved with the style, as the Views UI does, keeps its options.
   */
  public function testSaveViewWithGridStyle(): void {
    View::create([
      'id' => 'test_vactory_views_grid',
      'label' => 'Test vactory_views_grid',
      'base_table' => 'node_field_data',
      'display' => [
        'default' => [
          'id' => 'default',
          'display_plugin' => 'default',
          'display_title' => 'Default',
          'position' => 0,
          'display_options' => [],
        ],
      ],
    ])->save();

    $executable = Views::getView('test_vactory_views_grid');
    $executable->setDisplay('default');
    $display = $executable->display_handler;
    $display->setOption('style', ['type' => 'vactory_views_grid', 'options' => []]);
    // As the Views UI: the style fills its options, its form changes some.
    $style = $display->getPlugin('style');
    $this->assertSame('vactory_views_grid', $style->getPluginId());
    $options = [
      'md' => 'col-md-6',
      'lg' => 'col-lg-4',
      'wrapper_class_custom' => 'eq-height',
      'row_class_default' => 0,
    ] + $style->options;
    $display->setOption('style', ['type' => 'vactory_views_grid', 'options' => $options]);
    $executable->storage->save();

    $saved = View::load('test_vactory_views_grid')->getDisplay('default')['display_options']['style']['options'];
    $this->assertSame('col-xs-12', $saved['xs']);
    $this->assertSame('col-lg-4', $saved['lg']);
    $this->assertSame('eq-height', $saved['wrapper_class_custom']);
    $this->assertFalse($saved['row_class_default']);
    $this->assertSame('', $saved['row_class_custom']);
  }

  /**
   * The options of the style in the views shipped by the profile.
   *
   * Only the style options are checked: the rest of a view needs the
   * modules of its handlers.
   */
  public function testShippedViewsGridOptions(): void {
    $typed_config = $this->container->get('config.typed');
    $root = $this->container->get('extension.list.module')->getPath('vactory_views') . '/../..';
    $files = array_merge(
      glob("$root/modules/*/config/{install,optional}/views.view.*.yml", GLOB_BRACE) ?: [],
      glob("$root/modules/*/modules/*/config/{install,optional}/views.view.*.yml", GLOB_BRACE) ?: [],
    );
    $checked = 0;
    $errors = [];
    foreach ($files as $file) {
      $name = basename($file, '.yml');
      $data = Yaml::decode(file_get_contents($file));
      // The view reduced to the style of its grid displays.
      $styles = ['id' => $data['id'], 'display' => []];
      foreach ($data['display'] ?? [] as $id => $display) {
        $style = $display['display_options']['style'] ?? NULL;
        if (($style['type'] ?? NULL) === 'vactory_views_grid') {
          $styles['display'][$id] = [
            'id' => $id,
            'display_plugin' => $display['display_plugin'],
            'display_options' => ['style' => $style],
          ];
        }
      }
      if (!$styles['display']) {
        continue;
      }
      $checked += count($styles['display']);
      $result = $this->checkConfigSchema($typed_config, $name, $styles);
      foreach (is_array($result) ? $result : [] as $key => $error) {
        $errors[] = "$key: $error";
      }
    }
    $this->assertGreaterThan(0, $checked, 'No shipped view uses vactory_views_grid.');
    $this->assertSame([], $errors);
  }

}
