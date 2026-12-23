<?php

namespace Drupal\Tests\vactory_dynamic_field\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\vactory_decoupled\DynamicFieldManager;
use Drupal\vactory_dynamic_field\Plugin\Field\FieldFormatter\VactoryDynamicFormatter;
use Drupal\vactory_dynamic_field\ViewsToApi;

/**
 * The value stored from the popin wins over the defaults of the template.
 *
 * At the render of a dynamic_views field, by Drupal (VactoryDynamicFormatter)
 * and for the front (DynamicFieldManager), the value stored from the popin was
 * merged with the defaults of the template by array_merge($value, $defaults):
 * a key set in both, a limit for instance, took the value of the template.
 * The stored value wins now; a key left empty in the popin ('', []) keeps the
 * default of the template, as before (Redmine #73181).
 *
 * @group vactory_dynamic_field
 */
class DynamicViewsTemplateDefaultsTest extends UnitTestCase {

  /**
   * The configs given to ViewsToApi::normalize().
   */
  private array $normalized = [];

  /**
   * The settings of a template and the component stored from the popin.
   */
  private const SETTINGS = [
    'uuid' => 'template',
    'fields' => [
      'views' => [
        'type' => 'dynamic_views',
        'options' => [
          '#default_value' => [
            'views_id' => 'content_recent',
            'views_display_id' => 'block_1',
            'limit' => '6',
            'args' => ['template'],
            'fields' => ['id' => 'id', 'title' => 'title'],
          ],
        ],
      ],
    ],
  ];

  private const STORED = [
    'views' => [
      'views_id' => 'content_recent',
      'views_display_id' => 'block_1',
      'limit' => '2',
      'args' => ['a'],
      'fields' => ['title' => 'heading', 'created' => 'date'],
    ],
  ];

  /**
   * The fields given to the view: stored aliases win, template ones are kept.
   */
  private const EXPECTED_FIELDS = ['id' => 'id', 'title' => 'heading', 'created' => 'date'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $views_to_api = $this->createMock(ViewsToApi::class);
    $views_to_api->method('normalize')->willReturnCallback(function (array $config) {
      $this->normalized[] = $config;
      return [];
    });
    $module_handler = $this->createMock(ModuleHandlerInterface::class);
    $module_handler->method('moduleExists')->willReturn(FALSE);
    $container = new ContainerBuilder();
    $container->set('vactory.views.to_api', $views_to_api);
    $container->set('module_handler', $module_handler);
    \Drupal::setContainer($container);
  }

  /**
   * Render by Drupal: the stored limit wins.
   */
  public function testDrupalRender(): void {
    $this->renderByDrupal(self::STORED);
    $this->assertSame('2', $this->normalized[0]['limit']);
    $this->assertSame(['a'], $this->normalized[0]['args']);
    $this->assertSame(self::EXPECTED_FIELDS, $this->normalized[0]['fields']);
  }

  /**
   * Render by Drupal: a setting left empty takes the one of the template.
   */
  public function testDrupalRenderEmptyValue(): void {
    $stored = self::STORED;
    $stored['views']['limit'] = '';
    $stored['views']['args'] = '';
    $stored['views']['fields'] = [];
    $this->renderByDrupal($stored);
    $this->assertSame('6', $this->normalized[0]['limit']);
    $this->assertSame(['template'], $this->normalized[0]['args']);
    $this->assertSame(['id' => 'id', 'title' => 'title'], $this->normalized[0]['fields']);
  }

  /**
   * Answer read by the front: the stored limit wins.
   */
  public function testFrontAnswer(): void {
    if (!class_exists(DynamicFieldManager::class)) {
      $this->markTestSkipped('vactory_decoupled is not in the code base.');
    }
    $manager = (new \ReflectionClass(DynamicFieldManager::class))->newInstanceWithoutConstructor();
    $property = new \ReflectionProperty(DynamicFieldManager::class, 'viewsToApi');
    $property->setValue($manager, \Drupal::service('vactory.views.to_api'));
    $property = new \ReflectionProperty(DynamicFieldManager::class, 'moduleHandler');
    $property->setValue($manager, \Drupal::service('module_handler'));
    $component = self::STORED;
    $manager->applyFormatters(['fields'], self::SETTINGS, $component);
    $this->assertSame('2', $this->normalized[0]['limit']);
    $this->assertSame(['a'], $this->normalized[0]['args']);
    $this->assertSame(self::EXPECTED_FIELDS, $this->normalized[0]['fields']);
  }

  /**
   * Renders a component by Drupal.
   */
  private function renderByDrupal(array $component): void {
    $formatter = (new \ReflectionClass(VactoryDynamicFormatter::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(VactoryDynamicFormatter::class, 'applyFormatters');
    $method->invokeArgs($formatter, [['fields'], self::SETTINGS, &$component]);
  }

}
