<?php

namespace Drupal\Tests\vactory_dynamic_field\Kernel;

use Drupal\Core\Render\RenderContext;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Non multiple widgets render their values (Redmine #73014).
 *
 * The values of a non multiple widget are under content.0. The templates of
 * "D17 - Contenu libre" (vactory_default:17) and of the "Youtube video" and
 * "Media video" widgets (vactory_default:45, vactory_video_help) read
 * content.<field>, so the block was empty.
 *
 * @group vactory_dynamic_field
 */
#[RunTestsInSeparateProcesses]
class NonMultipleWidgetRenderTest extends KernelTestBase {

  use DeclaredDependenciesTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'filter'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpProfileSite();
    $this->installWithDependencies([
      'vactory_dynamic_field',
      'vactory_dynamic_field_default',
      'entity_test',
    ]);
    // The widgets of the "Video help" platform only. Its shipped config (a
    // media type) needs modules it does not declare: not installed here.
    $this->enableModules(['vactory_dynamic_field_video_help']);
    $this->installEntitySchema('entity_test');
    // The format of the field of the widget (options #format of settings.yml).
    FilterFormat::create([
      'format' => 'full_html',
      'name' => 'Full HTML',
    ])->save();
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
   * Widgets, saved values and the HTML expected in the rendered field.
   */
  public static function widgetProvider(): array {
    return [
      'D17 - Contenu libre' => [
        'vactory_default:17',
        [
          'content' => [
            'value' => '<p>Free <strong>content</strong> of D17</p>',
            'format' => 'full_html',
          ],
        ],
        '<p>Free <strong>content</strong> of D17</p>',
      ],
      'Youtube video (vactory_default)' => [
        'vactory_default:45',
        ['title' => 'Title of D45', 'video' => 'BZDyr2OpWBU'],
        '<p>Title of D45</p>',
      ],
      'Youtube video (video help)' => [
        'vactory_video_help:video-help-youtube',
        ['title' => 'Title of the video help', 'video' => 'BZDyr2OpWBU'],
        '<p>Title of the video help</p>',
      ],
      'Media video (video help)' => [
        'vactory_video_help:video-help-media',
        ['title' => 'Title of the media video help'],
        '<p>Title of the media video help</p>',
      ],
    ];
  }

  /**
   * The values of the widget are rendered, HTML of a text_format included.
   *
   * @dataProvider widgetProvider
   */
  public function testWidgetRendersValues(string $widget_id, array $values, string $expected): void {
    $entity = EntityTest::create([
      'field_df' => [
        'widget_id' => $widget_id,
        // The value saved by the modal for a non multiple widget.
        'widget_data' => json_encode([['_weight' => 1] + $values]),
      ],
    ]);
    $entity->save();
    $build = $entity->get('field_df')->view([
      'type' => 'field_wysiwyg_dynamic_formatter',
    ]);
    $renderer = $this->container->get('renderer');
    $html = (string) $renderer->executeInRenderContext(new RenderContext(), static fn() => $renderer->render($build));
    $this->assertStringContainsString($expected, $html);
  }

}
