<?php

namespace Drupal\Tests\vactory_page_import\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Exports pages to an Excel file, then reads the file back.
 *
 * Goes through the two services that use phpoffice/phpspreadsheet, with the
 * version resolved by composer (Redmine #72243).
 *
 * @group vactory_page_import
 */
#[RunTestsInSeparateProcesses]
class PageSpreadsheetRoundTripTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    // Declared dependency: PageImportService gets its template manager.
    'vactory_dynamic_field',
    'vactory_page_import',
  ];

  /**
   * Private files directory, on disk.
   *
   * The Excel reader opens the file with ZipArchive, which cannot read the
   * virtual file system of kernel tests.
   *
   * @var string
   */
  protected string $privateDirectory;

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem() {
    parent::setUpFilesystem();
    $this->privateDirectory = sys_get_temp_dir() . '/vactory_page_import_test_' . bin2hex(random_bytes(6));
    mkdir($this->privateDirectory, 0775, TRUE);
    $this->setSetting('file_private_path', $this->privateDirectory);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->container->get('file_system')->deleteRecursive($this->privateDirectory);
    parent::tearDown();
  }

  /**
   * The export file is read back as the same page data.
   */
  public function testExportThenImport(): void {
    $page = [
      'langcode' => 'fr',
      'id' => 'page-1',
      'machine_name' => 'page_test',
      'title' => 'Titre',
      'paragraphs' => [
        'paragraph_1|vactory_one' => [
          'title' => 'Bloc',
          'items' => ['a' => 1],
        ],
        'multiple_1|vactory_tabs' => [
          'tab_1' => ['label' => 'Onglet'],
        ],
      ],
    ];
    $page_ar = array_replace($page, ['langcode' => 'ar', 'title' => 'عنوان']);
    // A sheet title longer than 30 characters is shortened.
    $sheet_title = 'Page de test : un titre bien trop long';

    $uri = $this->container->get('vactory_page_import.export_helpers')
      ->createExcelFromArray([$sheet_title => [$page, $page_ar]]);
    $this->assertStringStartsWith('private://page-export/pages_', $uri);
    $path = $this->container->get('file_system')->realpath($uri);
    $this->assertFileExists($path);

    $data = $this->container->get('vactory_page_import.helpers')
      ->readExcelToArray($path);

    $expected_fr = [
      'langcode' => 'fr',
      'id' => 'page-1',
      'machine_name' => 'page_test',
      'title' => 'Titre',
      'paragraph_1|vactory_one' => [
        'title' => 'Bloc',
        'items' => '{"a":1}',
      ],
      'multiple_1|vactory_tabs' => [
        'tab_1' => ['label' => 'Onglet'],
      ],
    ];
    $arabic = ['langcode' => 'ar', 'title' => 'عنوان'];
    $expected_ar = array_replace($expected_fr, $arabic);
    $this->assertSame(['Page de test  un titre bien...'], array_keys($data));
    $this->assertSame(['fr' => $expected_fr, 'ar' => $expected_ar], $data['Page de test  un titre bien...']);
  }

}
