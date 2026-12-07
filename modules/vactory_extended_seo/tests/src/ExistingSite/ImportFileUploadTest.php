<?php

namespace Drupal\Tests\vactory_extended_seo\ExistingSite;

use Drupal\file\Entity\File;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;

/**
 * Uploads a file through the hreflang import form.
 *
 * The form passed file_validate_* validators, removed in Drupal 11: the
 * upload threw PluginNotFoundException (Redmine #72251).
 *
 * @group vactory_extended_seo
 */
class ImportFileUploadTest extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = ['vactory_extended_seo'];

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
    $this->drupalLogin($this->createUser(['administer site configuration']));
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
   * A CSV file under 1 MB is accepted.
   */
  public function testCsvIsAccepted(): void {
    $fid = $this->upload('hreflang.csv', "nid,url,title,langcode\n");
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextNotContains('Only files with the following extensions are allowed');
    $file = File::load($fid);
    $this->assertNotNull($file, 'The CSV file is saved.');
    $this->assertSame('hreflang.csv', $file->getFilename());
  }

  /**
   * Another extension is refused, with the message of the constraint.
   */
  public function testOtherExtensionIsRefused(): void {
    $fid = $this->upload('hreflang.txt', "nid,url,title,langcode\n");
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Only files with the following extensions are allowed: csv.');
    $this->assertNull($fid, 'No file is saved.');
  }

  /**
   * A CSV file over 1 MB is refused.
   */
  public function testFileOverOneMegabyteIsRefused(): void {
    $fid = $this->upload('big.csv', str_repeat("1,/a,title,fr\n", 80000));
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('exceeding the maximum file size of 1 MB');
    $this->assertNull($fid, 'No file is saved.');
  }

  /**
   * Uploads a file with the "Upload" button of the form.
   *
   * @return int|null
   *   The ID of the file saved by the upload, NULL when none is.
   */
  protected function upload(string $name, string $content): ?int {
    $path = sys_get_temp_dir() . '/' . $name;
    file_put_contents($path, $content);
    $this->localFiles[] = $path;
    $before = $this->lastFileId();

    $this->drupalGet('/admin/config/import-hreflang');
    $this->assertSession()->statusCodeEquals(200);
    $this->getSession()->getPage()->attachFileToField('files[file_data]', $path);
    $this->getSession()->getPage()->pressButton('file_data_upload_button');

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
