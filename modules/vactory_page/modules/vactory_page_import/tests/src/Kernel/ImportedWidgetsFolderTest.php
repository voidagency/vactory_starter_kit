<?php

namespace Drupal\Tests\vactory_page_import\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The widgets of the imported pages, in the private files (Redmine #73020).
 *
 * The import writes them in private://imported-pages-df. The platform read
 * sites/default/private/imported-pages-df, created without its parents: a
 * site without sites/default/private answered 500 on the templates of the
 * dashboard, and a site whose private files are elsewhere did not see its
 * imported widgets. Goes through the service of the route of the templates
 * (/api/vactory-dashboard/templates) and of the modal of the Dynamic Field.
 *
 * @group vactory_page_import
 */
#[RunTestsInSeparateProcesses]
class ImportedWidgetsFolderTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'vactory_dynamic_field',
    'vactory_page_import',
  ];

  /**
   * Private files directory, on disk, under a folder that does not exist.
   */
  protected string $privateDirectory = '';

  /**
   * The temporary folder that holds the private files directory.
   */
  protected string $temporaryRoot = '';

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem() {
    parent::setUpFilesystem();
    $this->temporaryRoot = sys_get_temp_dir() . '/vactory_page_import_df_' . bin2hex(random_bytes(6));
    $settings = [
      'testImportedWidgetIsListed' => $this->temporaryRoot . '/a/b/private',
      'testWithoutPrivateFiles' => '',
      'testDefaultPrivateFolder' => 'sites/default/private',
    ];
    $this->privateDirectory = $settings[$this->name()];
    $this->setSetting('file_private_path', $this->privateDirectory);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (is_dir($this->temporaryRoot)) {
      $this->container->get('file_system')->deleteRecursive($this->temporaryRoot);
    }
    parent::tearDown();
  }

  /**
   * Returns the widgets manager, the service of the lists of widgets.
   *
   * @return \Drupal\vactory_dynamic_field\WidgetsManager
   *   The widgets manager.
   */
  protected function manager() {
    return $this->container->get('vactory_dynamic_field.vactory_provider_manager');
  }

  /**
   * Writes an imported widget, as the import does.
   */
  protected function writeWidget(string $directory, string $name): void {
    mkdir($directory . '/' . $name, 0775, TRUE);
    file_put_contents($directory . '/' . $name . '/settings.yml', "name: 'Imported $name'\nmultiple: FALSE\ncategory: 'Imported'\nenabled: TRUE\nfields: {}\n");
  }

  /**
   * Private files elsewhere: the folder is created, its widgets are listed.
   */
  public function testImportedWidgetIsListed(): void {
    // The parents of the private files directory do not exist yet.
    $this->assertDirectoryDoesNotExist($this->privateDirectory);
    $this->assertSame([], $this->manager()->getWidgetsList()['vactory_page_import']);
    $this->assertDirectoryExists($this->privateDirectory . '/imported-pages-df');

    $this->writeWidget($this->privateDirectory . '/imported-pages-df', 'imported_test');
    $modal = $this->manager()->getModalWidgetsList();
    $this->assertArrayHasKey('vactory_page_import:imported_test', $modal['Imported']);
    $this->assertSame($this->privateDirectory . '/imported-pages-df', $this->manager()->getWidgetsPath('vactory_page_import:imported_test'));
  }

  /**
   * Without private files: no widget, no error, no folder created.
   */
  public function testWithoutPrivateFiles(): void {
    $this->assertSame('sites/default/private/imported-pages-df', $this->manager()->getWidgetsPath('vactory_page_import:any'));
    $this->assertIsArray($this->manager()->getModalWidgetsList());
    $this->assertArrayHasKey('vactory_page_import', $this->manager()->getWidgetsList());
  }

  /**
   * Characterization: private files in sites/default/private, as before.
   *
   * The folder and its widgets are the same as before #73020.
   */
  public function testDefaultPrivateFolder(): void {
    $directory = 'sites/default/private/imported-pages-df';
    // Removes only what the test creates.
    $created = match (TRUE) {
      is_dir($directory) => NULL,
      is_dir('sites/default/private') => $directory,
      default => 'sites/default/private',
    };
    $name = 'imported_test_' . bin2hex(random_bytes(4));
    try {
      $this->assertSame($directory, $this->manager()->getWidgetsPath('vactory_page_import:' . $name));
      $this->assertDirectoryExists($directory);
      $this->writeWidget($directory, $name);
      $list = $this->manager()->getWidgetsList();
      $this->assertArrayHasKey('vactory_page_import:' . $name, $list['vactory_page_import']);
    }
    finally {
      $this->container->get('file_system')->deleteRecursive($created ?? $directory . '/' . $name);
    }
  }

}
