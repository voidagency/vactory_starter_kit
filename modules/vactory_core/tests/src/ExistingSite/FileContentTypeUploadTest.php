<?php

namespace Drupal\Tests\vactory_core\ExistingSite;

use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Serialization\Yaml;
use Drupal\Core\Site\Settings;
use Drupal\field\Entity\FieldConfig;
use Drupal\file\Entity\File;
use Drupal\file\Upload\InputStreamUploadedFile;
use Drupal\media\Entity\Media;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * The content of every uploaded file must match its extension.
 *
 * Checked through the paths that run in production: the core upload handler
 * with the validators of a file field, the form of a webform rendered by
 * Drupal (managed_file) and the media form (image field widget).
 *
 * Redmine #72250.
 *
 * @group vactory_core
 */
class FileContentTypeUploadTest extends ExistingSiteBase {

  /**
   * Message of the VactoryFileContentType constraint.
   */
  const MESSAGE = 'does not match its extension';

  /**
   * Files written by the test outside file entities.
   *
   * @var string[]
   */
  protected array $paths = [];

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->paths as $path) {
      @unlink($path);
    }
    parent::tearDown();
  }

  /**
   * Upload handler, validators of a file field: refused content.
   */
  public function testFieldUploadRefusesContentNotMatchingExtension(): void {
    $count = $this->countFiles();
    $result = $this->uploadToField('file', 'field_media_file', 'report.pdf', 'Plain text, not a document.');
    $this->assertCount(1, $result->getViolations());
    $this->assertStringContainsString(self::MESSAGE, (string) $result->getViolations()->get(0)->getMessage());

    $result = $this->uploadToField('file', 'field_media_file', 'report.pdf', $this->png());
    $this->assertCount(1, $result->getViolations());
    $this->assertStringContainsString(self::MESSAGE, (string) $result->getViolations()->get(0)->getMessage());
    $this->assertSame($count, $this->countFiles(), 'No file entity is saved.');
  }

  /**
   * Upload handler, validators of a file field: legitimate files pass.
   */
  public function testFieldUploadAcceptsMatchingContent(): void {
    $uploads = [
      ['image', 'field_media_image', 'photo.png', $this->png()],
      ['image', 'field_media_image', 'photo.jpg', $this->jpeg()],
      ['file', 'field_media_file', 'report.pdf', $this->pdf()],
      ['file', 'field_media_file', 'letter.docx', $this->docx()],
      ['file', 'field_media_file', 'notes.txt', "name,city\nAmal,Rabat\n"],
    ];
    foreach ($uploads as [$bundle, $field, $filename, $body]) {
      $result = $this->uploadToField($bundle, $field, $filename, $body);
      $this->assertCount(0, $result->getViolations(), $filename);
      $this->markEntityForCleanup($result->getFile());
    }
  }

  /**
   * The check is off with $settings['vactory_core_file_content_check'].
   */
  public function testSettingDisablesTheCheck(): void {
    $settings = Settings::getAll();
    new Settings(['vactory_core_file_content_check' => FALSE] + $settings);
    try {
      $result = $this->uploadToField('file', 'field_media_file', 'report.pdf', 'Plain text, not a document.');
    }
    finally {
      new Settings($settings);
    }
    $this->assertCount(0, $result->getViolations());
    $this->markEntityForCleanup($result->getFile());
  }

  /**
   * Webform rendered by Drupal, managed_file element.
   */
  public function testWebformManagedFile(): void {
    $webform = Webform::create([
      'id' => 'test_content_' . strtolower($this->randomMachineName(8)),
      'title' => 'Content type test',
      'elements' => Yaml::encode([
        'attachment' => [
          '#type' => 'managed_file',
          '#title' => 'Attachment',
          '#file_extensions' => 'png jpg pdf docx csv',
        ],
      ]),
    ]);
    $webform->save();
    $this->markEntityForCleanup($webform);

    $count = $this->countFiles();
    $this->drupalGet('/webform/' . $webform->id());
    $this->submitForm(['files[attachment]' => $this->localFile('photo.png', 'Plain text, not an image.')], 'Submit');
    $this->assertSession()->pageTextContains(self::MESSAGE);
    $this->assertSame($count, $this->countFiles(), 'No file entity is saved.');
    $this->assertSame([], $this->submissions($webform->id()));

    $files = [
      'photo.png' => $this->png(),
      'photo.jpg' => $this->jpeg(),
      'report.pdf' => $this->pdf(),
      'letter.docx' => $this->docx(),
      'list.csv' => "name,city\nAmal,Rabat\n",
    ];
    foreach ($files as $filename => $body) {
      $this->drupalGet('/webform/' . $webform->id());
      $this->submitForm(['files[attachment]' => $this->localFile($filename, $body)], 'Submit');
      $this->assertSession()->pageTextNotContains(self::MESSAGE);
    }
    $submissions = $this->submissions($webform->id());
    $this->assertCount(5, $submissions);
    foreach ($submissions as $submission) {
      $this->markEntityForCleanup($submission);
      $file = File::load($submission->getElementData('attachment'));
      $this->assertNotNull($file);
      $this->markEntityForCleanup($file);
    }
  }

  /**
   * Media forms, file and image field widgets.
   */
  public function testMediaForms(): void {
    $this->drupalLogin($this->createUser([], NULL, TRUE));
    $count = $this->countFiles();
    $this->drupalGet('/media/add/file');
    $this->submitForm([
      'name[0][value]' => 'Refused document',
      'files[field_media_file_0]' => $this->localFile('report.pdf', $this->png()),
    ], 'Save');
    $this->assertSession()->pageTextContains(self::MESSAGE);
    $this->assertSame($count, $this->countFiles(), 'No file entity is saved.');

    $this->drupalGet('/media/add/image');
    $this->submitForm([
      'name[0][value]' => 'Accepted image',
      'files[field_media_image_0]' => $this->localFile('photo.png', $this->png()),
    ], 'Save');
    $this->assertSession()->pageTextNotContains(self::MESSAGE);
    $this->assertSession()->fieldExists('field_media_image[0][alt]');
    $this->submitForm(['field_media_image[0][alt]' => 'Alt'], 'Save');
    $this->assertMediaCreated('Accepted image', 'field_media_image');

    foreach (['report.pdf' => $this->pdf(), 'letter.docx' => $this->docx()] as $filename => $body) {
      $this->drupalGet('/media/add/file');
      $this->submitForm([
        'name[0][value]' => 'Accepted ' . $filename,
        'files[field_media_file_0]' => $this->localFile($filename, $body),
      ], 'Save');
      $this->assertSession()->pageTextNotContains(self::MESSAGE);
      $this->assertMediaCreated('Accepted ' . $filename, 'field_media_file');
    }
  }

  /**
   * Checks that a media item was created and marks it for cleanup.
   */
  protected function assertMediaCreated(string $name, string $field_name): void {
    $ids = \Drupal::entityQuery('media')->accessCheck(FALSE)->condition('name', $name)->execute();
    $this->assertCount(1, $ids, $name);
    $media = Media::load(reset($ids));
    $this->markEntityForCleanup($media);
    $this->markEntityForCleanup($media->get($field_name)->entity);
  }

  /**
   * Uploads a file through the core upload handler, as a field widget does.
   */
  protected function uploadToField(string $bundle, string $field_name, string $filename, string $body) {
    $field = FieldConfig::loadByName('media', $bundle, $field_name);
    $this->assertNotNull($field, "media.$bundle.$field_name");
    $validators = \Drupal::typedDataManager()->create($field->getItemDefinition())->getUploadValidators();
    $path = $this->localFile($filename, $body);
    $uploaded = new InputStreamUploadedFile($filename, $filename, $path, filesize($path));
    $destination = 'public://vactory-core-test';
    \Drupal::service('file_system')->prepareDirectory($destination, FileSystemInterface::CREATE_DIRECTORY);
    // $throw = FALSE (Drupal 10.3+): violations in the result, as the REST
    // resource does. With TRUE, Drupal 10 calls isValid(), not implemented by
    // InputStreamUploadedFile; Drupal 11 ignores the argument.
    return \Drupal::service('file.upload_handler')->handleFileUpload($uploaded, $validators, $destination, FileExists::Rename, FALSE);
  }

  /**
   * Writes a local file, removed in tearDown().
   */
  protected function localFile(string $filename, string $body): string {
    $dir = sys_get_temp_dir() . '/vactory_core_test_' . getmypid();
    if (!is_dir($dir)) {
      mkdir($dir);
    }
    $path = $dir . '/' . $this->randomMachineName(6) . '-' . $filename;
    file_put_contents($path, $body);
    $this->paths[] = $path;
    return $path;
  }

  /**
   * Number of file entities.
   */
  protected function countFiles(): int {
    return (int) \Drupal::entityQuery('file')->accessCheck(FALSE)->count()->execute();
  }

  /**
   * Submissions of a webform.
   *
   * @return \Drupal\webform\WebformSubmissionInterface[]
   *   The submissions.
   */
  protected function submissions(string $webform_id): array {
    \Drupal::entityTypeManager()->getStorage('webform_submission')->resetCache();
    return WebformSubmission::loadMultiple(\Drupal::entityQuery('webform_submission')
      ->accessCheck(FALSE)->condition('webform_id', $webform_id)->execute());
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
   * A JPEG image.
   */
  protected function jpeg(): string {
    ob_start();
    imagejpeg(imagecreatetruecolor(10, 10));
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

  /**
   * A minimal Word document (OOXML zip).
   */
  protected function docx(): string {
    $path = tempnam(sys_get_temp_dir(), 'docx');
    $zip = new \ZipArchive();
    $zip->open($path, \ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
    $zip->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"/>');
    $zip->close();
    $body = file_get_contents($path);
    unlink($path);
    return $body;
  }

}
