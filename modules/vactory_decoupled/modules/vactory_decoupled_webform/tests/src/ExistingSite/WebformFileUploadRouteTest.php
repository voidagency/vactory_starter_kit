<?php

namespace Drupal\Tests\vactory_decoupled_webform\ExistingSite;

use Drupal\Core\Serialization\Yaml;
use Drupal\file\Entity\File;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\webform\Entity\Webform;
use Drupal\webform\WebformInterface;

/**
 * The decoupled webform upload route, called over HTTP like the front does.
 *
 * @group vactory_decoupled_webform
 */
class WebformFileUploadRouteTest extends VactoryExistingSiteBase {

  /**
   * Machine name of the webform created for the test.
   *
   * @var string
   */
  protected string $webformId;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createWebform([
      'attachment' => [
        '#type' => 'managed_file',
        '#title' => 'Attachment',
        '#file_extensions' => 'txt',
      ],
    ]);
  }

  /**
   * A text file is stored, renamed with a unique prefix, with its content.
   */
  public function testFileIsCreated(): void {
    $response = $this->upload('attachment', 'notes été.txt', 'hello webform');
    $this->assertSame(201, $response['status'], $response['body']);

    $data = json_decode($response['body'], TRUE);
    $file = File::load($data['fid'][0]['value']);
    $this->assertNotNull($file);
    $this->markEntityForCleanup($file);
    $this->assertSame('notes été.txt', $file->getFilename());
    $this->assertMatchesRegularExpression('@/[0-9a-f]+-notes[^/]*\.txt$@', $file->getFileUri());
    $this->assertSame('hello webform', file_get_contents($file->getFileUri()));
  }

  /**
   * The response keeps the format read by the front.
   */
  public function testResponseFormat(): void {
    $response = $this->upload('attachment', 'notes.txt', 'hello webform');
    $this->assertSame(201, $response['status'], $response['body']);
    $data = json_decode($response['body'], TRUE);
    $file = $this->loadUploadedFile($data);

    $this->assertSame(['fid', 'file', 'preview'], array_keys($data));
    $this->assertSame([['value' => (int) $file->id()]], $data['fid']);
    $this->assertSame([
      'fid' => [['value' => (int) $file->id()]],
      'filename' => [['value' => 'notes.txt']],
      'filemime' => [['value' => 'text/plain']],
      'filesize' => [['value' => 13]],
    ], $data['file']);
    $this->assertSame('', $data['preview'], 'No preview without #file_preview.');

    // The file stays temporary until the submission uses it.
    $this->assertTrue($file->isTemporary());
    $this->assertSame(0, (int) $file->getOwnerId());
    $this->assertSame([], $response['cookies'], 'No session is opened for an anonymous upload.');
  }

  /**
   * With #file_preview, the response carries the download URL only.
   */
  public function testResponseFormatWithPreview(): void {
    $this->createWebform([
      'attachment' => [
        '#type' => 'managed_file',
        '#title' => 'Attachment',
        '#file_extensions' => 'txt',
        '#file_preview' => 'file',
      ],
    ]);
    $response = $this->upload('attachment', 'notes.txt', 'hello webform');
    $this->assertSame(201, $response['status'], $response['body']);
    $data = json_decode($response['body'], TRUE);
    $file = $this->loadUploadedFile($data);

    $this->assertSame(['_default'], array_keys($data['preview']));
    $this->assertStringContainsString('/file/' . $file->id() . '/download', $data['preview']['_default']);
  }

  /**
   * Without a file name in Content-Disposition the request is refused.
   */
  public function testMissingFilenameIsBadRequest(): void {
    $response = $this->upload('attachment', NULL, 'hello');
    $this->assertSame(400, $response['status'], $response['body']);
  }

  /**
   * An unknown webform or a field that is not a file element: 400.
   */
  public function testUnknownWebformOrFieldIsBadRequest(): void {
    $response = $this->upload('attachment', 'notes.txt', 'hello', 'missing_webform_' . strtolower($this->randomMachineName(6)));
    $this->assertSame(400, $response['status'], $response['body']);
    $response = $this->upload('missing_field', 'notes.txt', 'hello');
    $this->assertSame(400, $response['status'], $response['body']);
  }

  /**
   * Upload to a closed webform.
   *
   * Current behaviour: the upload is accepted, isOpen() returns a message
   * (truthy) for a closed webform.
   */
  public function testClosedWebform(): void {
    $webform = Webform::load($this->webformId);
    $webform->setStatus(WebformInterface::STATUS_CLOSED)->save();
    $response = $this->upload('attachment', 'notes.txt', 'hello');
    $this->assertSame(201, $response['status'], $response['body']);
    $this->loadUploadedFile(json_decode($response['body'], TRUE));
  }

  /**
   * An extension outside the element list is refused before any save.
   */
  public function testForbiddenExtensionIsRefused(): void {
    $response = $this->assertUploadCreatesNothing('attachment', 'script.php', '<?php echo 1;');
    $this->assertSame(422, $response['status'], $response['body']);
  }

  /**
   * Without #file_extensions, an extension outside webform's list is refused.
   */
  public function testDefaultExtensionsRefuseExecutable(): void {
    $this->createWebform([
      'attachment' => [
        '#type' => 'managed_file',
        '#title' => 'Attachment',
      ],
    ]);
    $response = $this->assertUploadCreatesNothing('attachment', 'tool.exe', 'MZ binary');
    $this->assertSame(422, $response['status'], $response['body']);
  }

  /**
   * An extension allowed by the element, without a File Entity file type.
   *
   * Current behaviour: refused by the file entity validation (file_type
   * undefined), nothing stored.
   */
  public function testElementExtensionWithoutFileType(): void {
    $this->createWebform([
      'attachment' => [
        '#type' => 'managed_file',
        '#title' => 'Attachment',
        '#file_extensions' => 'exe',
      ],
    ]);
    $response = $this->assertUploadCreatesNothing('attachment', 'tool.exe', 'MZ binary');
    $this->assertSame(422, $response['status'], $response['body']);
    $this->assertStringContainsString('file_type', $response['body']);
  }

  /**
   * Anonymous upload when the webform only lets authenticated users submit.
   *
   * Current behaviour: the upload is accepted.
   */
  public function testAnonymousWithoutCreateAccess(): void {
    $webform = Webform::load($this->webformId);
    $rules = $webform->getAccessRules();
    $rules['create']['roles'] = ['authenticated'];
    $webform->setAccessRules($rules)->save();

    $response = $this->upload('attachment', 'notes.txt', 'hello');
    $this->assertSame(201, $response['status'], $response['body']);
    $this->loadUploadedFile(json_decode($response['body'], TRUE));
  }

  /**
   * Upload to an element hidden by #access FALSE.
   *
   * Current behaviour: the upload is accepted.
   */
  public function testElementWithoutAccess(): void {
    $this->createWebform([
      'attachment' => [
        '#type' => 'managed_file',
        '#title' => 'Attachment',
        '#file_extensions' => 'txt',
        '#access' => FALSE,
      ],
    ]);
    $response = $this->upload('attachment', 'notes.txt', 'hello');
    $this->assertSame(201, $response['status'], $response['body']);
    $this->loadUploadedFile(json_decode($response['body'], TRUE));
  }

  /**
   * Upload to an element whose access rules exclude anonymous users.
   *
   * Current behaviour: the upload is accepted.
   */
  public function testElementAccessRules(): void {
    $this->createWebform([
      'attachment' => [
        '#type' => 'managed_file',
        '#title' => 'Attachment',
        '#file_extensions' => 'txt',
        '#access_create_roles' => ['authenticated'],
      ],
    ]);
    $response = $this->upload('attachment', 'notes.txt', 'hello');
    $this->assertSame(201, $response['status'], $response['body']);
    $this->loadUploadedFile(json_decode($response['body'], TRUE));
  }

  /**
   * Upload to an element inside a container hidden by #access FALSE.
   *
   * Current behaviour: the upload is accepted.
   */
  public function testElementInHiddenContainer(): void {
    $this->createWebform([
      'box' => [
        '#type' => 'container',
        '#access' => FALSE,
        'attachment' => [
          '#type' => 'managed_file',
          '#title' => 'Attachment',
          '#file_extensions' => 'txt',
        ],
      ],
    ]);
    $response = $this->upload('attachment', 'notes.txt', 'hello');
    $this->assertSame(201, $response['status'], $response['body']);
    $this->loadUploadedFile(json_decode($response['body'], TRUE));
  }

  /**
   * An image within the element resolution limits is stored.
   */
  public function testValidImageIsCreated(): void {
    $this->createImageWebform('100x100', '400x400');
    $response = $this->upload('picture', 'photo.png', $this->png(200, 150));
    $this->assertSame(201, $response['status'], $response['body']);
    $file = $this->loadUploadedFile(json_decode($response['body'], TRUE));
    $this->assertSame([200, 150], $this->imageSize($file->getFileUri()));
  }

  /**
   * An image smaller than #min_resolution.
   *
   * Current behaviour: the image is accepted.
   */
  public function testImageBelowMinResolution(): void {
    $this->createImageWebform('100x100', '');
    $response = $this->upload('picture', 'small.png', $this->png(20, 20));
    $this->assertSame(201, $response['status'], $response['body']);
    $this->loadUploadedFile(json_decode($response['body'], TRUE));
  }

  /**
   * An image larger than #max_resolution.
   *
   * Current behaviour: the image is stored at its original size.
   */
  public function testImageAboveMaxResolution(): void {
    $this->createImageWebform('', '50x50');
    $response = $this->upload('picture', 'big.png', $this->png(200, 100));
    $this->assertSame(201, $response['status'], $response['body']);
    $file = $this->loadUploadedFile(json_decode($response['body'], TRUE));
    $this->assertSame([200, 100], $this->imageSize($file->getFileUri()));
  }

  /**
   * Creates the webform used by the test and makes it the current one.
   */
  protected function createWebform(array $elements): void {
    $this->webformId = 'test_upload_' . strtolower($this->randomMachineName(8));
    $webform = Webform::create([
      'id' => $this->webformId,
      'title' => 'Upload route test',
      'elements' => Yaml::encode($elements),
    ]);
    $webform->save();
    $this->markEntityForCleanup($webform);
  }

  /**
   * Creates a webform with an image element and resolution limits.
   */
  protected function createImageWebform(string $min, string $max): void {
    $this->createWebform([
      'picture' => [
        '#type' => 'webform_image_file',
        '#title' => 'Picture',
        '#file_extensions' => 'png',
        '#min_resolution' => $min,
        '#max_resolution' => $max,
      ],
    ]);
  }

  /**
   * Uploads and checks that no file entity nor stored file is created.
   */
  protected function assertUploadCreatesNothing(string $field, string $filename, string $body): array {
    $count = $this->countFiles();
    $response = $this->upload($field, $filename, $body);
    $this->assertSame($count, $this->countFiles(), 'No file entity is saved.');
    $this->assertSame([], $this->storedFiles(), 'No file is written in the upload directory.');
    return $response;
  }

  /**
   * Sends the upload request of the front and returns status and body.
   */
  protected function upload(string $field, ?string $filename, string $body, ?string $webform_id = NULL): array {
    $headers = ['Content-Type' => 'application/octet-stream'];
    if ($filename !== NULL) {
      $headers['Content-Disposition'] = 'file; filename="' . $filename . '"';
    }
    $url = $this->baseUrl . '/webform_rest/' . ($webform_id ?? $this->webformId) . '/upload/' . $field . '?_format=json';
    $response = \Drupal::httpClient()->request('POST', $url, [
      'http_errors' => FALSE,
      'headers' => $headers,
      'body' => $body,
    ]);
    return [
      'status' => $response->getStatusCode(),
      'body' => (string) $response->getBody(),
      'cookies' => $response->getHeader('Set-Cookie'),
    ];
  }

  /**
   * Loads the file entity of an upload response and marks it for cleanup.
   */
  protected function loadUploadedFile(array $data): File {
    $file = File::load($data['fid'][0]['value']);
    $this->assertNotNull($file);
    $this->markEntityForCleanup($file);
    return $file;
  }

  /**
   * Number of file entities.
   */
  protected function countFiles(): int {
    return (int) \Drupal::entityQuery('file')->accessCheck(FALSE)->count()->execute();
  }

  /**
   * Files written under the upload directories of the current webform.
   */
  protected function storedFiles(): array {
    $found = [];
    foreach (['private', 'public'] as $scheme) {
      $dir = \Drupal::service('file_system')->realpath($scheme . '://webform/' . $this->webformId);
      if ($dir && is_dir($dir)) {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $item) {
          $found[] = $item->getPathname();
        }
      }
    }
    return $found;
  }

  /**
   * A PNG image of the given size.
   */
  protected function png(int $width, int $height): string {
    $image = imagecreatetruecolor($width, $height);
    ob_start();
    imagepng($image);
    return ob_get_clean();
  }

  /**
   * Width and height of a stored image.
   */
  protected function imageSize(string $uri): array {
    $image = \Drupal::service('image.factory')->get($uri);
    return [$image->getWidth(), $image->getHeight()];
  }

}
