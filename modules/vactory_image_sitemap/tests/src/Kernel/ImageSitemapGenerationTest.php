<?php

namespace Drupal\Tests\vactory_image_sitemap\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\media\Entity\Media;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once __DIR__ . '/../../fixtures/drush_backend_batch_process.php';

/**
 * Generates the image sitemap files through process(), as the cron does.
 *
 * @group vactory_image_sitemap
 */
#[RunTestsInSeparateProcesses]
class ImageSitemapGenerationTest extends KernelTestBase {

  use MediaTypeCreationTrait;

  /**
   * The module ships its settings without a config schema (Redmine #71770).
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
    'language',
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
    $this->installSchema('node', ['node_access']);
    $this->installConfig([
      'system',
      'field',
      'image',
      'language',
      'media',
      'node',
      'vactory_image_sitemap',
    ]);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->createMediaType('image', ['id' => 'image']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_image_media',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'media'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_image_media',
      'entity_type' => 'node',
      'bundle' => 'page',
      'translatable' => FALSE,
      'settings' => [
        'handler' => 'default:media',
        'handler_settings' => ['target_bundles' => ['image' => 'image']],
      ],
    ])->save();
  }

  /**
   * An image of a field that is not translatable is listed once.
   */
  public function testGeneratedFiles(): void {
    file_put_contents('public://photo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    $file = File::create([
      'uri' => 'public://photo.png',
      'filename' => 'photo.png',
    ]);
    $file->setPermanent();
    $file->save();
    $media = Media::create([
      'bundle' => 'image',
      'name' => 'Photo',
      'field_media_image' => ['target_id' => $file->id()],
    ]);
    $media->save();
    Node::create([
      'type' => 'page',
      'title' => 'Page with image',
      'field_image_media' => ['target_id' => $media->id()],
    ])->save();

    $this->container->get('vactory_image_sitemap.generator')->process();
    $this->runQueuedBatch();

    $default = $this->container->get('language_manager')->getDefaultLanguage()->getId();
    $files = [];
    foreach (['fr', $default] as $langcode) {
      $files[$langcode] = $this->generatedFile($langcode);
      $this->assertNotNull($files[$langcode], "The sitemap file of $langcode is written.");
    }
    $this->assertSame(1, substr_count($files[$default], '<image:title>photo.png</image:title>'), 'The image is listed once in the sitemap of the node language.');
    $this->assertSame(0, substr_count($files['fr'], '<image:title>photo.png</image:title>'), 'The image is not repeated in the sitemap of the other language.');
  }

  /**
   * Runs the operations of the batch queued by process(), as Drush would.
   */
  protected function runQueuedBatch(): void {
    $batch = &batch_get();
    $this->assertNotEmpty($batch['sets'] ?? [], 'process() queued the generation batch.');
    $context = ['results' => [], 'message' => ''];
    foreach ($batch['sets'][0]['operations'] as [$callback, $arguments]) {
      $arguments[] = &$context;
      call_user_func_array($callback, $arguments);
    }
  }

  /**
   * Contents of the generated sitemap of a language, or NULL.
   */
  protected function generatedFile(string $langcode): ?string {
    foreach (glob($this->siteDirectory . '/files/image_sitemap/' . $langcode . '_image_sitemap.xml') ?: [] as $path) {
      return file_get_contents($path);
    }
    foreach ($this->container->get('file_system')->scanDirectory('public://', '/^' . $langcode . '_image_sitemap\.xml$/') as $found) {
      return file_get_contents($found->uri);
    }
    return NULL;
  }

}
