<?php

namespace Drupal\Tests\vactory_decoupled_webform\ExistingSite;

use Drupal\Core\Serialization\Yaml;
use Drupal\file\Entity\File;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\webform\Entity\Webform;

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
    $this->webformId = 'test_upload_' . strtolower($this->randomMachineName(8));
    $webform = Webform::create([
      'id' => $this->webformId,
      'title' => 'Upload route test',
      'elements' => Yaml::encode([
        'attachment' => [
          '#type' => 'managed_file',
          '#title' => 'Attachment',
          '#file_extensions' => 'txt',
        ],
      ]),
    ]);
    $webform->save();
    $this->markEntityForCleanup($webform);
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
   * Without a file name in Content-Disposition the request is refused.
   */
  public function testMissingFilenameIsBadRequest(): void {
    $response = $this->upload('attachment', NULL, 'hello');
    $this->assertSame(400, $response['status'], $response['body']);
  }

  /**
   * An extension outside the element list is refused before any save.
   */
  public function testForbiddenExtensionIsRefused(): void {
    $count = $this->countFiles();
    $response = $this->upload('attachment', 'script.php', '<?php echo 1;');
    $this->assertSame(422, $response['status'], $response['body']);
    $this->assertSame($count, $this->countFiles(), 'No file entity is saved.');
  }

  /**
   * Sends the upload request of the front and returns status and body.
   */
  protected function upload(string $field, ?string $filename, string $body): array {
    $headers = ['Content-Type' => 'application/octet-stream'];
    if ($filename !== NULL) {
      $headers['Content-Disposition'] = 'file; filename="' . $filename . '"';
    }
    $url = $this->baseUrl . '/webform_rest/' . $this->webformId . '/upload/' . $field . '?_format=json';
    $response = \Drupal::httpClient()->request('POST', $url, [
      'http_errors' => FALSE,
      'headers' => $headers,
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

}
