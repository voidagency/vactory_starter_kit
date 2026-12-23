<?php

namespace Drupal\Tests\vactory_core\ExistingSite;

use Drupal\Core\Url;
use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;
use Drupal\media\MediaInterface;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * The content of a file uploaded through JSON:API must match its extension.
 *
 * Sent over HTTP to the JSON:API upload route of a file field
 * (POST /{prefix}/{entity_type}/{bundle}/{file_field}), authenticated by the
 * session cookie and its CSRF token, as a client of the API does.
 *
 * Redmine #72253.
 *
 * @group vactory_core
 */
class FileContentTypeJsonApiUploadTest extends ExistingSiteBase {

  /**
   * Message of the VactoryFileContentType constraint.
   */
  const MESSAGE = 'does not match its extension';

  /**
   * Value of jsonapi.settings:read_only before the test.
   *
   * @var bool|null
   */
  protected ?bool $readOnly = NULL;

  /**
   * Headers of the authenticated session: cookie and CSRF token.
   *
   * @var string[]
   */
  protected array $sessionHeaders = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Uploads are writes: JSON:API must accept them during the test.
    $config = \Drupal::configFactory()->getEditable('jsonapi.settings');
    $this->readOnly = (bool) $config->get('read_only');
    if ($this->readOnly) {
      $config->set('read_only', FALSE)->save();
      \Drupal::service('router.builder')->rebuild();
    }
    $this->drupalLogin($this->createUser([], NULL, TRUE));
    $session = $this->getSession();
    $cookies = [];
    foreach ($session->getDriver()->getClient()->getCookieJar()->all() as $cookie) {
      $cookies[] = $cookie->getName() . '=' . $cookie->getValue();
    }
    $session->visit($this->baseUrl . '/session/token');
    $this->sessionHeaders = [
      'Cookie' => implode('; ', $cookies),
      'X-CSRF-Token' => $session->getPage()->getContent(),
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if ($this->readOnly) {
      \Drupal::configFactory()->getEditable('jsonapi.settings')->set('read_only', TRUE)->save();
      \Drupal::service('router.builder')->rebuild();
    }
    parent::tearDown();
  }

  /**
   * File field: content not matching the extension is refused, nothing saved.
   *
   * On the upload route of a new resource and on the one of an existing
   * resource.
   */
  public function testFileFieldRefusesContentNotMatchingExtension(): void {
    $media = $this->createMediaItem('file');
    $count = $this->countFiles();
    foreach ([$media->uuid(), NULL] as $uuid) {
      foreach (['Plain text, not a document.', $this->png()] as $body) {
        $response = $this->upload('media--file', 'field_media_file', 'report.pdf', $body, $uuid);
        $this->assertSame(422, $response['status'], $response['body']);
        $this->assertStringContainsString(self::MESSAGE, $response['body']);
      }
    }
    $this->assertSame($count, $this->countFiles(), 'No file entity is saved.');
  }

  /**
   * Image field: text sent as a PNG is refused, nothing saved.
   */
  public function testImageFieldRefusesText(): void {
    $count = $this->countFiles();
    $response = $this->upload('media--image', 'field_media_image', 'photo.png', 'Plain text, not an image.');
    $this->assertSame(422, $response['status'], $response['body']);
    $this->assertSame($count, $this->countFiles(), 'No file entity is saved.');
  }

  /**
   * Legitimate files are saved and attached to the resource.
   *
   * Sent to the upload route of an existing resource: on a new resource, the
   * response of a successful upload depends on the JSON:API controller of the
   * project's core, outside the profile.
   */
  public function testMatchingContentIsAccepted(): void {
    $uploads = [
      ['image', 'field_media_image', 'photo.png', $this->png()],
      ['file', 'field_media_file', 'report.pdf', $this->pdf()],
    ];
    foreach ($uploads as [$bundle, $field, $filename, $body]) {
      $media = $this->createMediaItem($bundle);
      $response = $this->upload("media--$bundle", $field, $filename, $body, $media->uuid());
      $this->assertSame(200, $response['status'], $response['body']);
      $media = \Drupal::entityTypeManager()->getStorage('media')->loadUnchanged($media->id());
      $file = $media->get($field)->entity;
      $this->assertInstanceOf(File::class, $file, $filename);
      $this->markEntityForCleanup($file);
      $this->assertSame($body, file_get_contents($file->getFileUri()));
    }
  }

  /**
   * Creates a media item without file, removed after the test.
   */
  protected function createMediaItem(string $bundle): MediaInterface {
    $media = Media::create([
      'bundle' => $bundle,
      'name' => 'JSON:API upload ' . $this->randomMachineName(8),
    ]);
    $media->save();
    $this->markEntityForCleanup($media);
    return $media;
  }

  /**
   * Sends a file to the JSON:API upload route of a field.
   *
   * To the route of a new resource, or of the existing resource $uuid.
   */
  protected function upload(string $resource_type, string $field, string $filename, string $body, ?string $uuid = NULL): array {
    $route = "jsonapi.$resource_type.file_upload." . ($uuid ? 'existing_resource' : 'new_resource');
    $parameters = ['file_field_name' => $field] + ($uuid ? ['entity' => $uuid] : []);
    $url = $this->baseUrl . Url::fromRoute($route, $parameters)->toString();
    $response = \Drupal::httpClient()->request('POST', $url, [
      'http_errors' => FALSE,
      'headers' => $this->sessionHeaders + [
        'Accept' => 'application/vnd.api+json',
        'Content-Type' => 'application/octet-stream',
        'Content-Disposition' => 'file; filename="' . $filename . '"',
      ],
      'body' => $body,
    ]);
    return [
      'status' => $response->getStatusCode(),
      'body' => (string) $response->getBody(),
    ];
  }

  /**
   * Number of file entities.
   */
  protected function countFiles(): int {
    return (int) \Drupal::entityQuery('file')->accessCheck(FALSE)->count()->execute();
  }

  /**
   * A PNG image.
   */
  protected function png(): string {
    ob_start();
    imagepng(imagecreatetruecolor(10, 10));
    return ob_get_clean();
  }

  /**
   * A minimal PDF document.
   */
  protected function pdf(): string {
    return "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n"
      . "2 0 obj << /Type /Pages /Kids [] /Count 0 >> endobj\n"
      . "trailer << /Root 1 0 R >>\n%%EOF\n";
  }

}
