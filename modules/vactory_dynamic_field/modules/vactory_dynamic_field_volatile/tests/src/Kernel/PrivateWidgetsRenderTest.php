<?php

namespace Drupal\Tests\vactory_dynamic_field_volatile\Kernel;

use Drupal\Core\Render\RenderContext;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The templates of the private files are rendered (Redmine #73158).
 *
 * The volatile widgets (private://volatile-df) and the widgets of the
 * imported pages (private://imported-pages-df) are read from the private
 * files path of the site (#73020, #73138). When this path is absolute, as
 * outside of the root of Drupal, main.html.twig included the template by
 * this path, which the Twig loader does not find: the widgets were listed in
 * the modal, but not rendered ("Template ... is not defined"). Renders the
 * field of an entity with the formatter of the Dynamic Field.
 *
 * @group vactory_dynamic_field
 */
#[RunTestsInSeparateProcesses]
class PrivateWidgetsRenderTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'entity_test',
    'vactory_dynamic_field',
    'vactory_dynamic_field_volatile',
    'vactory_page_import',
  ];

  /**
   * Private files directory.
   */
  protected string $privateDirectory = '';

  /**
   * The folder the test creates, removed at the end.
   */
  protected string $temporaryRoot = '';

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem() {
    parent::setUpFilesystem();
    $folder = 'vactory_df_private_render_' . bin2hex(random_bytes(6));
    if (str_contains($this->dataName(), 'absolute')) {
      // Outside of the root of Drupal.
      $this->temporaryRoot = sys_get_temp_dir() . '/' . $folder;
      $this->privateDirectory = $this->temporaryRoot . '/private';
    }
    else {
      // Relative to the root of Drupal, as sites/default/private. Removed by
      // tearDown(), with sites/simpletest if the test creates it.
      $this->privateDirectory = 'sites/simpletest/' . $folder . '/private';
      $this->temporaryRoot = is_dir('sites/simpletest') ? 'sites/simpletest/' . $folder : 'sites/simpletest';
    }
    $this->setSetting('file_private_path', $this->privateDirectory);
    // The message of a template that fails, in the rendered field.
    $this->setSetting('df_errors_policy', ['show_message' => TRUE]);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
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
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if ($this->temporaryRoot && is_dir($this->temporaryRoot)) {
      $this->container->get('file_system')->deleteRecursive($this->temporaryRoot);
    }
    parent::tearDown();
  }

  /**
   * Platforms whose widgets are private files, by kind of private path.
   *
   * The relative path is the characterization: the same before and after
   * #73158.
   */
  public static function platforms(): array {
    return [
      'volatile, relative path' => ['vactory_dynamic_field_volatile', 'volatile-df'],
      'volatile, absolute path' => ['vactory_dynamic_field_volatile', 'volatile-df'],
      'imported pages, relative path' => ['vactory_page_import', 'imported-pages-df'],
      'imported pages, absolute path' => ['vactory_page_import', 'imported-pages-df'],
    ];
  }

  /**
   * The template of the widget and its static preview are rendered.
   */
  #[DataProvider('platforms')]
  public function testWidgetIsRendered(string $platform, string $folder): void {
    $name = 'render_test';
    $directory = $this->privateDirectory . '/' . $folder . '/' . $name;
    mkdir($directory, 0775, TRUE);
    file_put_contents("$directory/settings.yml", "name: 'Render test'\nmultiple: FALSE\ncategory: 'Tests'\nenabled: TRUE\nfields:\n  title:\n    type: text\n    label: 'Title'\n");
    file_put_contents("$directory/template.html.twig", '<p class="df-render-test">Template: {{ content.0.title }}</p>');
    file_put_contents("$directory/static.html.twig", '<p class="df-render-test">Static of the widget</p>');
    $widget_id = $platform . ':' . $name;
    $this->assertArrayHasKey($widget_id, $this->container->get('vactory_dynamic_field.vactory_provider_manager')->getWidgetsList()[$platform]);

    $html = $this->renderWidget($widget_id, ['0' => ['title' => 'Hello', '_weight' => 1]]);
    $this->assertStringContainsString('Template: Hello', $html);

    // Auto populated: the static template.
    $html = $this->renderWidget($widget_id, ['auto-populate' => TRUE]);
    $this->assertStringContainsString('Static of the widget', $html);
  }

  /**
   * Renders the field of an entity holding the widget.
   */
  protected function renderWidget(string $widget_id, array $data): string {
    $entity = EntityTest::create([
      'field_df' => [
        'widget_id' => $widget_id,
        'widget_data' => json_encode($data),
      ],
    ]);
    $entity->save();
    $build = $entity->get('field_df')->view(['type' => 'field_wysiwyg_dynamic_formatter']);
    $renderer = $this->container->get('renderer');
    return (string) $renderer->executeInRenderContext(new RenderContext(), static fn() => $renderer->render($build));
  }

}
