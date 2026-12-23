<?php

namespace Drupal\Tests\vactory_views\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\NodeType;
use Drupal\views\Entity\View;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A view with a date_vactory or datetime_vactory filter can be saved.
 *
 * The filters had no config schema: saving such a view failed in
 * Config::save() ("...filters.created.value.min doesn't exist"). Views data
 * gives the filter to a field (as a project's hook_views_data_alter() does),
 * and the view is saved like the Views UI does it: the handler fills its
 * options, setHandler() stores them. Kernel tests check the config schema
 * strictly.
 *
 * @group vactory_views
 */
#[RunTestsInSeparateProcesses]
class DateFilterSchemaTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'text',
    'datetime',
    'views',
    'better_exposed_filters',
    'vactory_views',
    'vactory_views_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installConfig(['node', 'views']);
    // A date field, for datetime_vactory (it filters datetime fields).
    FieldStorageConfig::create([
      'field_name' => 'field_date',
      'entity_type' => 'node',
      'type' => 'datetime',
      'settings' => ['datetime_type' => 'date'],
    ])->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldConfig::create([
      'field_name' => 'field_date',
      'entity_type' => 'node',
      'bundle' => 'page',
    ])->save();
  }

  /**
   * Each filter, with each value type its form offers.
   */
  public static function providerFilters(): array {
    $created = ['node_field_data', 'created', 'date_vactory'];
    $date = ['node__field_date', 'field_date_value', 'datetime_vactory'];
    return [
      'date_vactory, date' => [...$created, 'date', '2024-01-31'],
      'date_vactory, date_year' => [...$created, 'date_year', '2024'],
      'date_vactory, offset' => [...$created, 'offset', '-1 day'],
      'datetime_vactory, date' => [...$date, 'date', '2024-01-31'],
      'datetime_vactory, date_month' => [...$date, 'date_month', '01/2024'],
      'datetime_vactory, date_year' => [...$date, 'date_year', '2024'],
      'datetime_vactory, offset' => [...$date, 'offset', '-1 day'],
    ];
  }

  /**
   * The view saves, its filter keeps its plugin and value.
   *
   * @dataProvider providerFilters
   */
  public function testSaveViewWithFilter(string $table, string $field, string $plugin_id, string $type, string $value): void {
    $data_filter = [$table, $field, $plugin_id];
    $this->container->get('state')->set('vactory_views_test.filter', $data_filter);
    $this->container->get('views.views_data')->clear();

    View::create([
      'id' => 'test_date_vactory',
      'label' => 'Test date_vactory',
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

    $executable = Views::getView('test_date_vactory');
    $executable->addHandler('default', 'filter', $table, $field, [
      'exposed' => TRUE,
      'expose' => ['identifier' => 'date', 'label' => 'Date'],
      'value' => ['type' => $type, 'value' => $value],
    ], 'date');

    // As the Views UI: the handler fills its options, they are stored back.
    $executable->initHandlers();
    $handler = $executable->filter['date'];
    $this->assertSame($plugin_id, $handler->getPluginId());
    $executable->setHandler('default', 'filter', 'date', $handler->options);
    $executable->storage->save();

    $filter = View::load('test_date_vactory')->getDisplay('default')['display_options']['filters']['date'];
    $this->assertSame($plugin_id, $filter['plugin_id']);
    $this->assertSame($type, $filter['value']['type']);
    $this->assertSame($value, $filter['value']['value']);
    $this->assertSame('', $filter['value']['min']);
  }

}
