<?php

namespace Drupal\Tests\vactory_single_content_sync_extra\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vactory_core\Kernel\ModuleInstallTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Export of a dynamic field by single_content_sync: media and WYSIWYG.
 *
 * Kernel test since Redmine #73179: as a test of the existing site, it
 * installed single_content_sync, vactory_single_content_sync_extra and
 * vactory_decoupled on the site shared by the other tests. The export needs
 * no HTTP request: the modules are installed here as "drush en" does, with
 * the structure the test uses (page with paragraphs, component paragraph
 * with a dynamic field, image media). Same assertions.
 *
 * @group vactory_single_content_sync_extra
 */
#[RunTestsInSeparateProcesses]
class DynamicFieldImportExportTest extends ModuleInstallTestBase {

  use MediaTypeCreationTrait;
  use UserCreationTrait;

  const COLLECTION_SETTING = [
    'name' => 'DF title',
    'multiple' => FALSE,
    'enabled' => TRUE,
    'fields' => [
      'image' => [
        'type' => 'image',
        'label' => 'Image',
      ],
    ],
  ];

  const WYSIWYG_COLLECTION_SETTING = [
    'name' => 'DF title',
    'multiple' => FALSE,
    'enabled' => TRUE,
    'fields' => [
      'content' => [
        'type' => 'text_format',
        'label' => "Content",
        'options' => [
          '#format' => 'full_html',
        ],
      ],
    ],
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('module_installer')->install([
      'node',
      'media',
      'file_entity',
      'paragraphs',
      'vactory_dynamic_field',
      'vactory_single_content_sync_extra',
    ]);

    // An image media type, a component paragraph with a dynamic field, a page
    // with paragraphs: as on the sites of the profile.
    // The image media type may come with the modules installed.
    if (!MediaType::load('image')) {
      $this->createMediaType('image', ['id' => 'image']);
    }
    ParagraphsType::create(['id' => 'vactory_component', 'label' => 'Component'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_vactory_component',
      'entity_type' => 'paragraph',
      'type' => 'field_wysiwyg_dynamic',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_vactory_component',
      'entity_type' => 'paragraph',
      'bundle' => 'vactory_component',
    ])->save();
    NodeType::create(['type' => 'vactory_page', 'name' => 'Page'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_vactory_paragraphs',
      'entity_type' => 'node',
      'type' => 'entity_reference_revisions',
      'cardinality' => -1,
      'settings' => ['target_type' => 'paragraph'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_vactory_paragraphs',
      'entity_type' => 'node',
      'bundle' => 'vactory_page',
    ])->save();

    // An administrator, as the test of the existing site logged in.
    $this->setUpCurrentUser([], [], TRUE);
  }

  /**
   * Test dynamic field media export.
   */
  public function testDynamicFieldMediaExport() {
    // Prepare the DF.
    $df_name = 'test-df-title';
    $widget_id = $this->createVolatileDf(self::COLLECTION_SETTING, $df_name);

    $file_values = [
      'uri' => 'public://test_image.jpg',
      'filename' => 'test_image.jpg',
      'type' => 'image',
      'width' => 50,
      'height' => 50,
    ];

    $image_file = $this->createFile($file_values);

    $image_media = $this->createMedia([
      'bundle' => 'image',
      'name' => 'Test image media',
      'field_media_image' => [
        'target_id' => $image_file->id(),
      ],
    ]);

    $widget_data = [
      [
        'image' => [
          uniqid() => [
            'selection' => [
              [
                'target_id' => (string) $image_media->id(),
              ],
            ],
          ],
        ],
      ],
    ];

    $paragraph = $this->createParagraph([
      'type' => 'vactory_component',
      'field_vactory_component' => [
        'widget_id' => $widget_id,
        'widget_data' => json_encode($widget_data),
      ],
    ]);

    $node = $this->createNode([
      'type' => 'vactory_page',
      'title' => 'Test dynamic field import page',
      'status' => 1,
      'moderation_state' => 'published',
      'field_vactory_paragraphs' => [
        [
          'target_id' => $paragraph->id(),
          'target_revision_id' => $paragraph->getRevisionId(),
        ],
      ],
    ]);

    $content_exporter = \Drupal::service('single_content_sync.exporter');
    $exported = $content_exporter->getFieldValue($node->get('field_vactory_paragraphs'));
    $widget_data = $exported[0]['custom_fields']['field_vactory_component'][0]['widget_data'];
    $decoded_data = json_decode($widget_data, TRUE);
    $decoded_data = reset($decoded_data);

    $this->assertIsArray($decoded_data['image']);

    $this->assertArrayHasKey('single_content_sync_media', $decoded_data['image']);
    $scsm = $decoded_data['image']['single_content_sync_media'];

    $this->assertArrayHasKey('exported_media', $scsm);
    $this->assertIsArray($scsm['exported_media']);
    $this->assertNotEmpty($scsm['exported_media']);

    $exported_media = $scsm['exported_media'][0];

    $this->assertArrayHasKey('uuid', $exported_media);
    $this->assertEquals($image_media->uuid(), $exported_media['uuid']);

    $this->assertArrayHasKey('entity_type', $exported_media);
    $this->assertEquals('media', $exported_media['entity_type']);

    $this->assertArrayHasKey('bundle', $exported_media);
    $this->assertEquals('image', $exported_media['bundle']);
  }

  /**
   * Test dynamic field wysiwyg export.
   */
  public function testDynamicFieldWysiwygExport() {
    // Prepare the DF.
    $df_name = 'test-df-wysiwyg';
    $widget_id = $this->createVolatileDf(self::WYSIWYG_COLLECTION_SETTING, $df_name);

    $file_values = [
      'uri' => 'public://test_image.jpg',
      'filename' => 'test_image.jpg',
      'type' => 'image',
      'width' => 50,
      'height' => 50,
    ];

    $file = $this->createFile($file_values);
    $uri = $file->getFileUri();
    $path = \Drupal::service('file_system')->realpath($uri);
    $url = \Drupal::service('file_url_generator')->generateAbsoluteString($uri);

    // Récupérer les dimensions dynamiquement.
    [$width, $height] = getimagesize($path);

    // Construire le HTML du contenu WYSIWYG.
    $contentHtml = sprintf(
      '<p><strong>titre content bold</strong></p><p><em>titre content bold</em></p><img data-entity-uuid="%s" data-entity-type="file" src="%s" width="%d" height="%d" alt="test decortive de l\'image">',
      $file->uuid(),
      $url,
      $width,
      $height
    );

    $widget_data = [
      [
        'content' => [
          'value' => $contentHtml,
          'format' => 'full_html',
        ],
      ],
    ];

    $paragraph = $this->createParagraph([
      'type' => 'vactory_component',
      'field_vactory_component' => [
        'widget_id' => $widget_id,
        'widget_data' => json_encode($widget_data),
      ],
    ]);

    $node = $this->createNode([
      'type' => 'vactory_page',
      'title' => 'Test dynamic field wysiwyg import page',
      'status' => 1,
      'moderation_state' => 'published',
      'field_vactory_paragraphs' => [
        [
          'target_id' => $paragraph->id(),
          'target_revision_id' => $paragraph->getRevisionId(),
        ],
      ],
    ]);

    $content_exporter = \Drupal::service('single_content_sync.exporter');
    $exported = $content_exporter->getFieldValue($node->get('field_vactory_paragraphs'));
    $widget_data = $exported[0]['custom_fields']['field_vactory_component'][0]['widget_data'];
    $decoded_data = json_decode($widget_data, TRUE);
    $decoded_data = reset($decoded_data);

    $this->assertIsArray($decoded_data['content']);

    $this->assertArrayHasKey('embed_entities', $decoded_data['content']);
    $embed_entities = $decoded_data['content']['embed_entities'];
    $this->assertIsArray($embed_entities);
    $this->assertCount(1, $embed_entities);
    $embed_entity = reset($embed_entities);

    $this->assertArrayHasKey('uuid', $embed_entity);
    $this->assertEquals($file->uuid(), $embed_entity['uuid']);

    $this->assertArrayHasKey('entity_type', $embed_entity);
    $this->assertEquals('file', $embed_entity['entity_type']);

    $this->assertArrayHasKey('bundle', $embed_entity);
    $this->assertEquals('image', $embed_entity['bundle']);

    $this->assertArrayHasKey('base_fields', $embed_entity);
  }

  /**
   * The id of a dynamic field template; the export does not read it.
   */
  protected function createVolatileDf(array $settings, string $name): string {
    return 'vactory_single_content_sync_extra_test:' . $name;
  }

  /**
   * Creates a file entity, with a red image for an image.
   */
  protected function createFile(array $values): File {
    if (($values['type'] ?? NULL) === 'image') {
      $image = imagecreatetruecolor($values['width'] ?? 10, $values['height'] ?? 10);
      imagefill($image, 0, 0, imagecolorallocate($image, 255, 0, 0));
      imagejpeg($image, $this->container->get('file_system')->realpath($values['uri']));
      imagedestroy($image);
      unset($values['width'], $values['height']);
    }
    $file = File::create($values);
    $file->save();
    return $file;
  }

  /**
   * Creates a media.
   */
  protected function createMedia(array $values): Media {
    $media = Media::create($values);
    $media->save();
    return $media;
  }

  /**
   * Creates a paragraph.
   */
  protected function createParagraph(array $values): Paragraph {
    $paragraph = Paragraph::create($values);
    $paragraph->save();
    return $paragraph;
  }

  /**
   * Creates a node.
   */
  protected function createNode(array $values): Node {
    unset($values['moderation_state']);
    $node = Node::create($values);
    $node->save();
    return $node;
  }

}
