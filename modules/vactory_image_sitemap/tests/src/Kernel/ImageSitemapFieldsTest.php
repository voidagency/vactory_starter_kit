<?php

namespace Drupal\Tests\vactory_image_sitemap\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once __DIR__ . '/../../fixtures/drush_backend_batch_process.php';

/**
 * Tests which media fields the image sitemap generation reads.
 *
 * Goes through ImageSitemapGenerator::process(), the code run by the cron
 * (Redmine #71780).
 *
 * @group vactory_image_sitemap
 */
#[RunTestsInSeparateProcesses]
class ImageSitemapFieldsTest extends KernelTestBase {

  use MediaTypeCreationTrait;

  /**
   * The module's shipped config has no schema yet (Redmine #71770).
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'image',
    'media',
    'node',
    'text',
    'vactory_image_sitemap',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installEntitySchema('node');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig([
      'system',
      'field',
      'image',
      'media',
      'node',
      'vactory_image_sitemap',
    ]);

    $this->createMediaType('image', ['id' => 'image']);
    $this->createMediaType('file', ['id' => 'document']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->addMediaField('field_any_media', NULL);
    $this->addMediaField('field_document_only', ['document' => 'document']);

    // An image in use, so that process() looks at the fields.
    file_put_contents('public://photo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    $file = File::create([
      'uri' => 'public://photo.png',
      'filename' => 'photo.png',
    ]);
    $file->setPermanent();
    $file->save();
    Media::create([
      'bundle' => 'image',
      'name' => 'Photo',
      'field_media_image' => ['target_id' => $file->id()],
    ])->save();
  }

  /**
   * A media field without target bundles (all media types) is read.
   */
  public function testFieldWithoutTargetBundles(): void {
    $this->container->get('vactory_image_sitemap.generator')->process();

    $batch = &batch_get();
    $this->assertNotEmpty($batch['sets'] ?? [], 'process() queued the generation batch.');
    $operation = $batch['sets'][0]['operations'][0];
    $fields = array_column($operation[1][1], 'field_name');
    $this->assertContains('field_any_media', $fields, 'A field open to every media type can hold images.');
    $this->assertNotContains('field_document_only', $fields, 'A field limited to other media types is skipped.');
  }

  /**
   * Adds a media reference field to the page type.
   *
   * @param string $name
   *   Field name.
   * @param array|null $target_bundles
   *   Allowed media types; NULL for all of them.
   */
  protected function addMediaField(string $name, ?array $target_bundles): void {
    FieldStorageConfig::create([
      'field_name' => $name,
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'media'],
    ])->save();
    FieldConfig::create([
      'field_name' => $name,
      'entity_type' => 'node',
      'bundle' => 'page',
      'settings' => [
        'handler' => 'default:media',
        'handler_settings' => ['target_bundles' => $target_bundles],
      ],
    ])->save();
  }

}
