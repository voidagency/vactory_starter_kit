<?php

namespace Drupal\Tests\vactory_seo_noindex\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\vactory_seo_noindex\Form\SettingsForm;

/**
 * Reads the paths to exclude from the Excel model shipped with the module.
 *
 * Goes through phpoffice/phpspreadsheet with the version resolved by
 * composer (Redmine #72243).
 *
 * @group vactory_seo_noindex
 */
class NoindexExcelImportTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'path_alias',
    'vactory_seo_noindex',
  ];

  /**
   * Public files directory, on disk, as on a site.
   *
   * Not the virtual file system of kernel tests.
   *
   * @var string
   */
  protected string $publicDirectory;

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem() {
    parent::setUpFilesystem();
    $this->publicDirectory = sys_get_temp_dir() . '/vactory_seo_noindex_test_' . bin2hex(random_bytes(6));
    mkdir($this->publicDirectory, 0775, TRUE);
    $this->setSetting('file_public_path', $this->publicDirectory);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->container->get('file_system')->deleteRecursive($this->publicDirectory);
    parent::tearDown();
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
  }

  /**
   * The shipped .xls model, uploaded as a managed file, is read into paths.
   *
   * The file is given by its URI (public://…): phpspreadsheet 3.10.10 and
   * later refuse stream wrappers, the form must hand them the real path.
   */
  public function testModelFile(): void {
    $model = $this->container->get('extension.path.resolver')
      ->getPath('module', 'vactory_seo_noindex') . '/example/noindex-model.xls';
    $uri = $this->container->get('file_system')
      ->copy($model, 'public://noindex-model.xls');
    $file = File::create(['uri' => $uri]);
    $file->save();

    $paths = SettingsForm::create($this->container)->getExcelData($file->id());

    $this->assertNotEmpty($paths);
    foreach ($paths as $path) {
      $this->assertIsString($path);
      $this->assertStringStartsWith('/', $path);
      $this->assertStringNotContainsString('/en/', $path);
    }
  }

  /**
   * The upload field accepts an .xls file and refuses another extension.
   *
   * Drupal 11 no longer knows the file_validate_* validators: an unknown
   * validator throws a PluginNotFoundException on upload.
   */
  public function testUploadValidators(): void {
    $form = SettingsForm::create($this->container)->buildForm([], new FormState());
    $validators = $form['artifact']['#upload_validators'];
    $validator = $this->container->get('file.validator');

    $xls = File::create([
      'uri' => 'public://paths.xls',
      'filename' => 'paths.xls',
    ]);
    $this->assertCount(0, $validator->validate($xls, $validators));

    $txt = File::create([
      'uri' => 'public://paths.txt',
      'filename' => 'paths.txt',
    ]);
    $this->assertCount(1, $validator->validate($txt, $validators));
  }

}
