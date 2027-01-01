<?php

namespace Drupal\Tests\vactory_dynamic_field\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\NodeType;
use Drupal\views\Entity\View;
use Drupal\vactory_dynamic_field\Element\DynamicViews;
use Drupal\vactory_dynamic_field\ViewsToApi;
use Drupal\vactory_dynamic_field_views_test\Plugin\views\argument\RecorderArgument;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The operator of a reference filter of a dynamic view (Redmine #73247).
 *
 * The values of a reference filter of a dynamic view of the dynamic field
 * were always joined by "+" (OR), with no way to choose AND. Each filter
 * now has its own operator, chosen in the form of the filter: OR joins the
 * values by "+", AND by ",".
 *
 * @group vactory_dynamic_field
 */
#[RunTestsInSeparateProcesses]
class ViewsToApiFilterOperatorsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'taxonomy',
    'views',
    'vactory_dynamic_field',
    'vactory_dynamic_field_views_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'node', 'filter']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    RecorderArgument::$received = [];
    // A view whose two contextual filters record the argument they receive.
    View::create([
      'id' => 'vdf_operators',
      'label' => 'Operators',
      'base_table' => 'node_field_data',
      'display' => [
        'default' => [
          'id' => 'default',
          'display_plugin' => 'default',
          'display_title' => 'Default',
          'position' => 0,
          'display_options' => [
            'access' => ['type' => 'none'],
            'arguments' => [
              'first' => [
                'id' => 'vdf_recorder',
                'table' => 'node_field_data',
                'field' => 'vdf_recorder',
              ],
              'second' => [
                'id' => 'vdf_recorder',
                'table' => 'node_field_data',
                'field' => 'vdf_recorder',
              ],
            ],
          ],
        ],
      ],
    ])->save();
  }

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    // Read by the exposed terms; vactory_core, heavy, is not enabled.
    $container->register('vactory_core.slug_manager', \stdClass::class);
  }

  /**
   * Normalizes a dynamic view config, as the formatter does.
   *
   * @param array $config
   *   The saved value of the dynamic_views field.
   */
  private function normalize(array $config): void {
    $views_to_api = new ViewsToApi();
    $views_to_api->normalize($config + [
      'views_id' => 'vdf_operators',
      'views_display_id' => 'default',
    ]);
  }

  /**
   * The values of a filter set to AND are joined by a comma.
   */
  public function testAndJoinsValuesByComma(): void {
    $this->normalize([
      'filters' => [
        'tags' => [
          ['target_id' => 1],
          ['target_id' => 2],
          ['target_id' => 3],
        ],
      ],
      'filters_operators' => ['tags' => 'AND'],
    ]);
    $this->assertSame(['1,2,3'], RecorderArgument::$received);
  }

  /**
   * The values of a filter set to OR are joined by a plus.
   */
  public function testOrJoinsValuesByPlus(): void {
    $this->normalize([
      'filters' => [
        'tags' => [
          ['target_id' => 1],
          ['target_id' => 2],
          ['target_id' => 3],
        ],
      ],
      'filters_operators' => ['tags' => 'OR'],
    ]);
    $this->assertSame(['1+2+3'], RecorderArgument::$received);
  }

  /**
   * Without a chosen operator, the filter stays joined by OR, as before.
   */
  public function testWithoutOperatorTheFilterStaysOr(): void {
    $this->normalize([
      'filters' => [
        'tags' => [
          ['target_id' => 1],
          ['target_id' => 2],
          ['target_id' => 3],
        ],
      ],
    ]);
    $this->assertSame(['1+2+3'], RecorderArgument::$received);
  }

  /**
   * Each filter keeps its own operator, the other does not impose it.
   */
  public function testEachFilterKeepsItsOwnOperator(): void {
    $this->normalize([
      'filters' => [
        'tags' => [
          ['target_id' => 1],
          ['target_id' => 2],
          ['target_id' => 3],
        ],
        'authors' => [
          ['target_id' => 4],
          ['target_id' => 5],
        ],
      ],
      'filters_operators' => [
        'tags' => 'AND',
        'authors' => 'OR',
      ],
    ]);
    $this->assertSame(['1,2,3', '4+5'], RecorderArgument::$received);
  }

  /**
   * A filter with a single value gives that value, whatever the operator.
   */
  public function testSingleValueHasNoSeparator(): void {
    $this->normalize([
      'filters' => [
        'tags' => [['target_id' => 7]],
      ],
      'filters_operators' => ['tags' => 'AND'],
    ]);
    $this->assertSame(['7'], RecorderArgument::$received);

    RecorderArgument::$received = [];
    $this->normalize([
      'filters' => [
        'tags' => [['target_id' => 7]],
      ],
      'filters_operators' => ['tags' => 'OR'],
    ]);
    $this->assertSame(['7'], RecorderArgument::$received);
  }

  /**
   * The form of a reference filter offers the choice between ET and OU.
   */
  public function testFormOffersAndOr(): void {
    $element = [
      '#default_value' => [],
      'args_filters' => [
        'tags' => [
          'type' => 'taxonomy',
          'label' => 'Tags',
          'bundle' => 'tags',
        ],
      ],
    ];
    $form_state = new FormState();
    DynamicViews::processElement($element, $form_state, $element);

    $this->assertSame('select', $element['filters_operators']['tags']['#type']);
    $options = $element['filters_operators']['tags']['#options'];
    $this->assertArrayHasKey('AND', $options);
    $this->assertArrayHasKey('OR', $options);
    // The operator chosen in the form is the default of the element.
    $this->assertSame('OR', $element['filters_operators']['tags']['#default_value']);

    $element = [
      '#default_value' => ['filters_operators' => ['tags' => 'AND']],
      'args_filters' => [
        'tags' => [
          'type' => 'taxonomy',
          'label' => 'Tags',
          'bundle' => 'tags',
        ],
      ],
    ];
    DynamicViews::processElement($element, $form_state, $element);
    $this->assertSame('AND', $element['filters_operators']['tags']['#default_value']);
  }

}
