<?php

namespace Drupal\Tests\vactory_dynamic_field\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Render\Markup;
use Drupal\Tests\UnitTestCase;
use Drupal\vactory_dynamic_field\Plugin\Field\FieldWidget\FormWidgetTrait;

/**
 * The optional filters of a JSON:API collection come from the widget only.
 *
 * @group vactory_dynamic_field
 */
class JsonApiCollectionOptionalFiltersTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $module_handler = $this->createMock(ModuleHandlerInterface::class);
    $module_handler->method('moduleExists')->willReturn(FALSE);
    $container = new ContainerBuilder();
    $container->set('module_handler', $module_handler);
    $container->set('config.factory', $this->getConfigFactoryStub([
      'system.file' => ['default_scheme' => 'public'],
    ]));
    \Drupal::setContainer($container);
  }

  /**
   * Returns the default value of the element, as ModalForm builds it.
   *
   * @param array $widget
   *   The default value declared by the widget settings.
   * @param array $value
   *   The value given to the form.
   *
   * @return array
   *   The default value of the element.
   */
  private function defaultValue(array $widget, array $value): array {
    $builder = new class() {

      use FormWidgetTrait {
        getFormElement as public;
      }

    };
    $form = [];
    $element = $builder->getFormElement('json_api_collection', Markup::create('JSON:API'), $value, ['#default_value' => $widget], $form, new FormState(), '', 'collection', 0);
    return $element['#default_value'];
  }

  /**
   * The widget decides which filters exist, the value keeps what was entered.
   */
  public function testOptionalFiltersComeFromTheWidget(): void {
    $widget = [
      'resource' => 'node--vactory_news',
      'filters' => ['page[limit]=3'],
      'optional_filters' => ['vactory_news_theme' => 'taxonomy_term'],
    ];
    $value = [
      'filters' => ['page[limit]=6'],
      'optional_filters' => ['other' => 'node'],
      'optional_filters_data' => ['taxonomy_term' => ['vactory_news_theme' => 3]],
    ];
    $default = $this->defaultValue($widget, $value);
    $this->assertSame(['vactory_news_theme' => 'taxonomy_term'], $default['optional_filters']);
    $this->assertSame(['page[limit]=6'], $default['filters']);
    $this->assertSame($value['optional_filters_data'], $default['optional_filters_data']);
    $this->assertSame('node--vactory_news', $default['resource']);
  }

  /**
   * A widget without optional filters never gets any.
   */
  public function testWidgetWithoutOptionalFilters(): void {
    $default = $this->defaultValue(['resource' => 'node--vactory_news'], ['optional_filters' => ['other' => 'node']]);
    $this->assertSame([], $default['optional_filters']);
  }

}
