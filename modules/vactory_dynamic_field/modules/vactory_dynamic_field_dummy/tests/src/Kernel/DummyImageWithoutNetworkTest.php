<?php

namespace Drupal\Tests\vactory_dynamic_field_dummy\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\vactory_dynamic_field_dummy\Fixtures\NetworkRecorder;
use Drupal\vactory_dynamic_field_dummy\Services\GenerateDummyPageService;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once __DIR__ . '/../../fixtures/NetworkRecorder.php';

/**
 * Images of the dummy content come from the module, never from the network.
 *
 * The image of a dummy page was downloaded from picsum.photos: without network
 * access (a CI runner), the generation failed (Redmine #72981). The network
 * wrappers of PHP (http, https, ftp, ftps) are replaced by a recorder that
 * refuses every request.
 *
 * @group vactory_dynamic_field
 */
#[RunTestsInSeparateProcesses]
class DummyImageWithoutNetworkTest extends KernelTestBase {

  use MediaTypeCreationTrait;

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
    'vactory_dynamic_field_dummy',
  ];

  /**
   * Settings of a template with one image field.
   */
  private const SETTINGS = [
    'fields' => [
      'image' => ['type' => 'image', 'label' => 'Image'],
    ],
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'field', 'image', 'media']);
    $this->createMediaType('image', ['id' => 'image']);
    NetworkRecorder::register();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    NetworkRecorder::unregister();
    parent::tearDown();
  }

  /**
   * Without example, the image is one of the images shipped by the module.
   */
  public function testImageWithoutExampleIsShipped(): void {
    $content = GenerateDummyPageService::prepareContent(self::SETTINGS);

    $this->assertSame([], NetworkRecorder::$requests);
    $this->assertContains($this->imageOf($content), $this->shippedImages());
  }

  /**
   * A remote example is not downloaded: a shipped image replaces it.
   */
  public function testRemoteExampleIsNotDownloaded(): void {
    $content = GenerateDummyPageService::prepareContent(self::SETTINGS + [
      'examples' => ['fields' => [['image' => 'https://www.example.com/photo.jpg']]],
    ]);

    $this->assertSame([], NetworkRecorder::$requests);
    $this->assertContains($this->imageOf($content), $this->shippedImages());
  }

  /**
   * A local example is used (behaviour unchanged).
   */
  public function testLocalExampleIsUsed(): void {
    $example = $this->root . '/core/misc/druplicon.png';

    $content = GenerateDummyPageService::prepareContent(self::SETTINGS + [
      'examples' => ['fields' => [['image' => $example]]],
    ]);

    $this->assertSame([], NetworkRecorder::$requests);
    $this->assertSame(file_get_contents($example), $this->imageOf($content));
  }

  /**
   * An example on a local stream wrapper (public://) is used.
   */
  public function testPublicExampleIsUsed(): void {
    file_put_contents('public://example.png', file_get_contents($this->root . '/core/misc/druplicon.png'));

    $content = GenerateDummyPageService::prepareContent(self::SETTINGS + [
      'examples' => ['fields' => [['image' => 'public://example.png']]],
    ]);

    $this->assertSame(file_get_contents('public://example.png'), $this->imageOf($content));
  }

  /**
   * Other schemes are refused (allow list): a shipped image replaces them.
   */
  public function testOtherSchemesAreRefused(): void {
    $png = base64_encode(file_get_contents($this->root . '/core/misc/druplicon.png'));
    $examples = [
      'ftp://example.com/photo.jpg',
      'ftps://example.com/photo.jpg',
      "data://image/png;base64,$png",
      "data:image/png;base64,$png",
    ];
    foreach ($examples as $example) {
      $content = GenerateDummyPageService::prepareContent(self::SETTINGS + [
        'examples' => ['fields' => [['image' => $example]]],
      ]);
      $this->assertContains($this->imageOf($content), $this->shippedImages(), $example);
    }
    $this->assertSame([], NetworkRecorder::$requests);
  }

  /**
   * Contents of the image file of the media generated for the image field.
   */
  private function imageOf(array $content): string {
    $value = reset($content[0]['image']);
    $media = Media::load($value['selection'][0]['target_id']);
    $this->assertNotNull($media);
    return file_get_contents($media->get('field_media_image')->entity->getFileUri());
  }

  /**
   * Contents of the images shipped by the module.
   */
  private function shippedImages(): array {
    $directory = dirname(__DIR__, 3) . '/assets/images';
    return array_map('file_get_contents', glob($directory . '/*.jpg'));
  }

}
