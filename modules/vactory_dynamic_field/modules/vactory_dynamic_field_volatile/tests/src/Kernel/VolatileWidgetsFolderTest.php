<?php

namespace Drupal\Tests\vactory_dynamic_field_volatile\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\vactory_dynamic_field_dummy\Form\GeneratePageForm;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The volatile widgets, in the private files (Redmine #73138).
 *
 * They are written in private://volatile-df. The platform read
 * sites/default/private/volatile-df, created without its parents and without
 * check: a site without sites/default/private got warnings, and a site whose
 * private files are elsewhere did not see its volatile widgets. Goes through
 * the form of the dummy page (/admin/dyanmic_fields/generate), which lists
 * the widgets of all platforms.
 *
 * @group vactory_dynamic_field
 */
#[RunTestsInSeparateProcesses]
class VolatileWidgetsFolderTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'vactory_dynamic_field',
    'vactory_dynamic_field_volatile',
    'vactory_dynamic_field_dummy',
  ];

  /**
   * Private files directory, on disk.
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
    $this->temporaryRoot = sys_get_temp_dir() . '/vactory_volatile_df_' . bin2hex(random_bytes(6));
    $settings = [
      'testVolatileWidgetIsListed' => $this->temporaryRoot . '/a/b/private',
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
   * Writes a volatile widget.
   */
  protected function writeWidget(string $directory, string $name): void {
    mkdir($directory . '/' . $name, 0775, TRUE);
    file_put_contents($directory . '/' . $name . '/settings.yml', "name: 'Volatile $name'\nmultiple: FALSE\ncategory: 'Volatile'\nenabled: TRUE\nfields: {}\n");
  }

  /**
   * Returns the widgets offered by the form of the dummy page.
   *
   * @return string[]
   *   The ids of the widgets of the checkboxes.
   */
  protected function dummyPageWidgets(): array {
    $form = $this->container->get('form_builder')->getForm(GeneratePageForm::class);
    $ids = [];
    foreach ($form['advanced']['templates_tabs'] as $key => $category) {
      if (str_starts_with((string) $key, '#') || !isset($category['widgets'])) {
        continue;
      }
      foreach ($category['widgets'] as $index => $row) {
        if (is_int($index)) {
          $ids = array_merge($ids, array_keys($row['items']['selected_widget']));
        }
      }
    }
    return $ids;
  }

  /**
   * Private files elsewhere: the folder is created, its widgets are listed.
   */
  public function testVolatileWidgetIsListed(): void {
    // The parents of the private files directory do not exist yet.
    $this->assertDirectoryDoesNotExist($this->privateDirectory);
    $this->assertNotContains('vactory_dynamic_field_volatile:volatile_test', $this->dummyPageWidgets());
    $this->assertDirectoryExists($this->privateDirectory . '/volatile-df');

    $this->writeWidget($this->privateDirectory . '/volatile-df', 'volatile_test');
    $this->assertContains('vactory_dynamic_field_volatile:volatile_test', $this->dummyPageWidgets());
    $this->assertArrayHasKey('vactory_dynamic_field_volatile:volatile_test', $this->manager()->getWidgetsList()['vactory_dynamic_field_volatile']);
    $this->assertSame($this->privateDirectory . '/volatile-df', $this->manager()->getWidgetsPath('vactory_dynamic_field_volatile:volatile_test'));
  }

  /**
   * Without private files: the former folder, not created.
   */
  public function testWithoutPrivateFiles(): void {
    $this->assertSame('sites/default/private/volatile-df', $this->manager()->getWidgetsPath('vactory_dynamic_field_volatile:any'));
  }

  /**
   * Characterization: private files in sites/default/private, as before.
   *
   * The folder and its widgets are the same as before #73138.
   */
  public function testDefaultPrivateFolder(): void {
    $directory = 'sites/default/private/volatile-df';
    // Removes only what the test creates.
    $created = match (TRUE) {
      is_dir($directory) => NULL,
      is_dir('sites/default/private') => $directory,
      default => 'sites/default/private',
    };
    $name = 'volatile_test_' . bin2hex(random_bytes(4));
    try {
      $this->assertSame($directory, $this->manager()->getWidgetsPath('vactory_dynamic_field_volatile:' . $name));
      $this->assertDirectoryExists($directory);
      $this->writeWidget($directory, $name);
      $this->assertContains('vactory_dynamic_field_volatile:' . $name, $this->dummyPageWidgets());
    }
    finally {
      $this->container->get('file_system')->deleteRecursive($created ?? $directory . '/' . $name);
    }
  }

}
