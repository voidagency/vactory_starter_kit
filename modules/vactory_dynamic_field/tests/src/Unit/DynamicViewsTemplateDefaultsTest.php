<?php

namespace Drupal\Tests\vactory_dynamic_field\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\vactory_decoupled\DynamicFieldManager;
use Drupal\vactory_dynamic_field\Plugin\Field\FieldFormatter\VactoryDynamicFormatter;
use Drupal\vactory_dynamic_field\ViewsToApi;

/**
 * Characterization: the defaults of the template win over the stored value.
 *
 * At the render of a dynamic_views field, by Drupal (VactoryDynamicFormatter)
 * and for the front (DynamicFieldManager), the value stored from the popin is
 * merged with the defaults of the template by array_merge($value, $defaults):
 * a key set in both, a limit for instance, takes the value of the template.
 * Frozen here as it is (Redmine #73181); a change is a decision of its own.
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
    ],
  ];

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
   * Render by Drupal: the limit of the template wins.
   */
  public function testDrupalRender(): void {
    $formatter = (new \ReflectionClass(VactoryDynamicFormatter::class))->newInstanceWithoutConstructor();
    $component = self::STORED;
    $method = new \ReflectionMethod(VactoryDynamicFormatter::class, 'applyFormatters');
    $method->invokeArgs($formatter, [['fields'], self::SETTINGS, &$component]);
    $this->assertSame('6', $this->normalized[0]['limit']);
    $this->assertSame(['a'], $this->normalized[0]['args']);
  }

  /**
   * Answer read by the front: the limit of the template wins.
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
    $this->assertSame('6', $this->normalized[0]['limit']);
    $this->assertSame(['a'], $this->normalized[0]['args']);
  }

}
