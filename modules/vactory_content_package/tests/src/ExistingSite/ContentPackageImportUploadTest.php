<?php

namespace Drupal\Tests\vactory_content_package\ExistingSite;

use Drupal\file\Entity\File;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;

/**
 * Uploads a file through the content package import form.
 *
 * The form passed file_validate_* validators to file_save_upload(), removed
 * in Drupal 11: the upload threw PluginNotFoundException (Redmine #72251).
 *
 * @group vactory_content_package
 */
class ContentPackageImportUploadTest extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = ['vactory_content_package'];

  /**
   * Local files written by the test.
   *
   * @var string[]
   */
  protected array $localFiles = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalLogin($this->createUser(['administer vactory_content_package configuration']));
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->localFiles as $path) {
      @unlink($path);
    }
    parent::tearDown();
  }

  /**
   * A ZIP file is accepted.
   *
   * The archive holds no folder of content: nothing is imported.
   */
  public function testZipIsAccepted(): void {
    $path = sys_get_temp_dir() . '/package.zip';
    $zip = new \ZipArchive();
    $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    $zip->addFromString('readme.txt', 'Empty package.');
    $zip->close();
    $this->localFiles[] = $path;

    $fid = $this->upload($path);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextNotContains('Only files with the following extensions are allowed');
    $file = File::load($fid);
    $this->assertNotNull($file, 'The ZIP file is saved.');
    $this->assertSame('package.zip', $file->getFilename());
  }

  /**
   * Another extension is refused, with the message of the constraint.
   */
  public function testOtherExtensionIsRefused(): void {
    $path = sys_get_temp_dir() . '/package.txt';
    file_put_contents($path, 'Not an archive.');
    $this->localFiles[] = $path;

    $fid = $this->upload($path);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Only files with the following extensions are allowed: zip.');
    $this->assertNull($fid, 'No file is saved.');
  }

  /**
   * Submits the form with the given file.
   *
   * @return int|null
   *   The ID of the file saved by the upload, NULL when none is.
   */
  protected function upload(string $path): ?int {
    $before = $this->lastFileId();
    $this->drupalGet('/admin/config/system/vactory-content-package');
    $this->assertSession()->statusCodeEquals(200);
    $this->getSession()->getPage()->attachFileToField('files[upload]', $path);
    $this->getSession()->getPage()->pressButton('Start process');

    $after = $this->lastFileId();
    if ($after === $before) {
      return NULL;
    }
    $this->markEntityForCleanup(File::load($after));
    return $after;
  }

  /**
   * The highest file ID.
   */
  protected function lastFileId(): int {
    $ids = \Drupal::entityTypeManager()->getStorage('file')->getQuery()
      ->accessCheck(FALSE)
      ->sort('fid', 'DESC')
      ->range(0, 1)
      ->execute();
    return (int) reset($ids);
  }

}
