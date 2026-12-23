<?php

declare(strict_types=1);

namespace Drupal\Tests\vactory_dynamic_import\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\vactory_dynamic_import\Form\DynamicImportExecute;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The upload check keeps the configured delimiter when it trims the header.
 *
 * Redmine #73243: the header was trimmed, then the file was written back with
 * a comma whatever the configured delimiter.
 *
 * @coversDefaultClass \Drupal\vactory_dynamic_import\Form\DynamicImportExecute
 * @group vactory_dynamic_import
 */
#[RunTestsInSeparateProcesses]
class DynamicImportExecuteDelimiterTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'migrate',
    'migrate_plus',
    'vactory_migrate',
    'vactory_dynamic_import',
  ];

  /**
   * The CSV file uploaded by the test.
   *
   * @var string
   */
  protected string $csvPath;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->config('vactory_migrate.settings')->set('delimiter', ';')->save();
    $this->config('migrate_plus.migration.vdi_delimiter_test')
      ->set('id', 'vdi_delimiter_test')
      ->set('label', 'VDI delimiter test')
      ->set('source', ['plugin' => 'csv', 'ids' => ['id']])
      ->save();
    $this->csvPath = tempnam(sys_get_temp_dir(), 'vdi') . '.csv';
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (file_exists($this->csvPath)) {
      unlink($this->csvPath);
    }
    parent::tearDown();
  }

  /**
   * The checked file is written back with ";", its header trimmed.
   *
   * @covers ::validateForm
   */
  public function testUploadCheckKeepsConfiguredDelimiter(): void {
    file_put_contents($this->csvPath, " id ; title ;body \n1;Hello, world;First\n2;Plain;Second\n");
    $file = File::create(['uri' => $this->csvPath]);
    $file->save();

    $form_state = (new FormState())
      ->setTriggeringElement(['#name' => 'op'])
      ->setValue('migration', 'migrate_plus.migration.vdi_delimiter_test')
      ->setValue('csv', [$file->id()]);
    $form = [];
    DynamicImportExecute::create($this->container)->validateForm($form, $form_state);

    $handle = fopen($this->csvPath, 'r');
    $rows = [];
    while (($row = fgetcsv($handle, NULL, ';', '"', '\\')) !== FALSE) {
      $rows[] = $row;
    }
    fclose($handle);

    $this->assertSame([
      ['id', 'title', 'body'],
      ['1', 'Hello, world', 'First'],
      ['2', 'Plain', 'Second'],
    ], $rows, 'The file keeps the ";" delimiter, its header trimmed and the comma of a value intact.');
    $this->assertSame([], $form_state->getErrors());
  }

}
