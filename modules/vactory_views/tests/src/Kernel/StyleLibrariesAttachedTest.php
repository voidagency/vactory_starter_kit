<?php

namespace Drupal\Tests\vactory_views\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\views\Entity\View;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The slider and masonry styles attach their library to the rendered view.
 *
 * The preprocess functions attached the libraries to a separate array
 * rendered by a separate renderPlain call: the attachments stayed in
 * that render and never reached the page, so slider.js and masonry.js
 * were not loaded (Redmine #73204).
 *
 * @group vactory_views
 */
#[RunTestsInSeparateProcesses]
class StyleLibrariesAttachedTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'text',
    'filter',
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
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'node', 'filter', 'views']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    Node::create(['type' => 'page', 'title' => 'Item', 'status' => 1])->save();
  }

  /**
   * The styles and the library each one needs.
   */
  public static function providerStyles(): array {
    return [
      'slider' => ['vactory_views_slider', 'vactory_views/slider'],
      'masonry' => ['vactory_views_masonry', 'vactory_views/masonry'],
    ];
  }

  /**
   * Rendering a view with the style bubbles its library up to the response.
   */
  #[DataProvider('providerStyles')]
  public function testLibraryAttached(string $style, string $library): void {
    View::create([
      'id' => 'test_vactory_views_style',
      'label' => 'Test vactory_views style',
      'base_table' => 'node_field_data',
      'display' => [
        'default' => [
          'id' => 'default',
          'display_plugin' => 'default',
          'display_title' => 'Default',
          'position' => 0,
          'display_options' => [
            'style' => ['type' => $style, 'options' => []],
            'row' => ['type' => 'fields', 'options' => []],
            'fields' => [
              'title' => [
                'id' => 'title',
                'table' => 'node_field_data',
                'field' => 'title',
                'plugin_id' => 'field',
                'entity_type' => 'node',
                'entity_field' => 'title',
              ],
            ],
          ],
        ],
      ],
    ])->save();

    $build = Views::getView('test_vactory_views_style')->buildRenderable('default');
    $html = (string) $this->container->get('renderer')->renderRoot($build);

    $this->assertStringContainsString('Item', $html, 'The view renders its row.');
    $this->assertContains($library, $build['#attached']['library'] ?? []);
  }

}
