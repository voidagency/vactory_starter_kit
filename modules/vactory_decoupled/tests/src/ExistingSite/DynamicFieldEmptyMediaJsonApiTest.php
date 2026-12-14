<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\node\NodeInterface;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;

/**
 * JSON:API of a Dynamic Field whose media selection is empty.
 *
 * An image, video, file or remote video field left empty keeps a selection
 * row without media id. DynamicFieldManager loaded the media with that empty
 * id: AssertionError (500) where assertions are on, otherwise an "_error"
 * entry and a warning (Redmine #72702, same defect as #72455 in the Drupal
 * rendering). A file field filled from a content sheet key whose media is
 * missing ended in a fatal error. Fetched over HTTP, as the Next front does.
 *
 * @group vactory_decoupled
 */
class DynamicFieldEmptyMediaJsonApiTest extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = [
    'vactory_dynamic_field',
    'vactory_page',
    'vactory_content_sheets',
  ];

  /**
   * Widget with one field of each media type.
   */
  private const WIDGET_SETTINGS = [
    'name' => 'Test empty media widget',
    'multiple' => FALSE,
    'category' => 'Test',
    'enabled' => TRUE,
    'fields' => [
      'image' => ['type' => 'image', 'label' => 'Image'],
      'video' => ['type' => 'video', 'label' => 'Video'],
      'file' => ['type' => 'file', 'label' => 'File'],
      'remote_video' => ['type' => 'remote_video', 'label' => 'Remote video'],
    ],
  ];

  /**
   * Stored value of an empty media field: a selection row without id.
   */
  private const EMPTY_SELECTION = [['target_id' => NULL, 'weight' => 0]];

  /**
   * An empty media field gives an empty value, without error.
   *
   * @dataProvider emptyFieldProvider
   */
  public function testEmptySelection(string $field, array $expected): void {
    $component = $this->fetchComponent('df-empty-' . str_replace('_', '-', $field), [
      $field => $this->mediaField(self::EMPTY_SELECTION),
    ]);

    $this->assertSame($expected, $component[$field]);
  }

  /**
   * Media fields and their value when the selection is empty.
   */
  public static function emptyFieldProvider(): array {
    return [
      'image' => ['image', []],
      'video' => ['video', []],
      'file' => ['file', []],
      // Kept as stored when no media is found, as before.
      'remote_video' => ['remote_video', ['selection' => self::EMPTY_SELECTION]],
    ];
  }

  /**
   * Valid media are formatted as before.
   */
  public function testValidSelections(): void {
    [$image, $document] = $this->createImageAndFileMedia();

    $component = $this->fetchComponent('df-valid-media', [
      'image' => $this->mediaField([['target_id' => (string) $image->id()]]),
      'file' => $this->mediaField([['target_id' => (string) $document->id()]]),
    ]);

    $this->assertValidMedia($component, $document->id());
  }

  /**
   * An empty row next to a valid media is left out.
   */
  public function testEmptyRowNextToValidMedia(): void {
    [$image, $document] = $this->createImageAndFileMedia();

    $component = $this->fetchComponent('df-mixed-media', [
      'image' => $this->mediaField([
        ['target_id' => (string) $image->id()],
        ...self::EMPTY_SELECTION,
      ]),
      'file' => $this->mediaField([
        ...self::EMPTY_SELECTION,
        ['target_id' => (string) $document->id()],
      ]),
    ]);

    $this->assertValidMedia($component, $document->id());
  }

  /**
   * A content sheet key that points to a missing media gives an empty file.
   */
  public function testContentSheetWithMissingMedia(): void {
    $key = 'file:df-missing-' . strtolower($this->randomMachineName(8));
    $database = \Drupal::database();
    $langcodes = array_keys(\Drupal::languageManager()->getLanguages());
    foreach ($langcodes as $langcode) {
      $database->insert('vactory_content_sheets')
        ->fields([
          'key' => $key,
          'langcode' => $langcode,
          'content' => '2147483000',
        ])
        ->execute();
    }
    try {
      $field = $this->mediaField([]);
      $field[array_key_first($field)]['media_google_sheet'] = $key;
      $component = $this->fetchComponent('df-sheet-media', ['file' => $field]);
    }
    finally {
      $database->delete('vactory_content_sheets')->condition('key', $key)->execute();
    }

    $this->assertSame([], $component['file']);
  }

  /**
   * Creates an image media and a file media.
   */
  private function createImageAndFileMedia(): array {
    $image = $this->createMedia([
      'bundle' => 'image',
      'name' => 'DF empty media image',
      'field_media_image' => [
        'target_id' => $this->createFile([
          'uri' => 'public://df_empty_media.jpg',
          'filename' => 'df_empty_media.jpg',
          'type' => 'image',
          'width' => 40,
          'height' => 30,
        ])->id(),
      ],
    ]);
    $document = $this->createMedia([
      'bundle' => 'file',
      'name' => 'DF empty media file',
      'field_media_file' => [
        'target_id' => $this->createFile([
          'uri' => 'public://df_empty_media.txt',
          'filename' => 'df_empty_media.txt',
          'type' => 'document',
        ])->id(),
      ],
    ]);
    return [$image, $document];
  }

  /**
   * The image and the file are formatted, one entry each.
   */
  private function assertValidMedia(array $component, int|string $document_id): void {
    $this->assertCount(1, $component['image']);
    $this->assertStringEndsWith('df_empty_media.jpg', $component['image'][0]['_default']);
    $this->assertSame('DF empty media image', $component['image'][0]['file_name']);
    $this->assertEquals(40, $component['image'][0]['meta']['width']);
    $this->assertEquals(30, $component['image'][0]['meta']['height']);

    $this->assertCount(1, $component['file']);
    $this->assertStringEndsWith('df_empty_media.txt', $component['file'][0]['_default']);
    $this->assertSame('DF empty media file', $component['file'][0]['file_name']);
    $this->assertEquals($document_id, $component['file'][0]['fid']);
  }

  /**
   * Value of a media field: one entry keyed by a random id, as the widget.
   */
  private function mediaField(array $selection): array {
    return [uniqid() => ['selection' => $selection]];
  }

  /**
   * Creates a page with the widget, fetches it by JSON:API, returns the data.
   */
  private function fetchComponent(string $df_name, array $values): array {
    $widget_id = $this->createVolatileDf(self::WIDGET_SETTINGS, $df_name);
    $paragraph = $this->createParagraph([
      'type' => 'vactory_component',
      'field_vactory_component' => [
        'widget_id' => $widget_id,
        'widget_data' => json_encode([$values]),
      ],
    ]);
    $node = $this->createNode([
      'type' => 'vactory_page',
      'title' => 'DF empty media ' . $this->randomMachineName(8),
      'status' => 1,
      'moderation_state' => 'published',
      'field_vactory_paragraphs' => [
        [
          'target_id' => $paragraph->id(),
          'target_revision_id' => $paragraph->getRevisionId(),
        ],
      ],
    ]);
    assert($node instanceof NodeInterface);

    $json = $this->fetchNodeJsonApi($node, $node->language()->getId(), 200, ['include' => 'field_vactory_paragraphs']);

    $field = $json['included'][0]['attributes']['field_vactory_component'];
    $this->assertSame($widget_id, $field['widget_id']);
    $widget_data = json_decode($field['widget_data'], TRUE);
    return $widget_data['components'][0];
  }

}
