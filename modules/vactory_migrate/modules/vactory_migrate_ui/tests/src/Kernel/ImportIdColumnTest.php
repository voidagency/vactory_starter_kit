<?php

declare(strict_types=1);

namespace Drupal\Tests\vactory_migrate_ui\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\vactory_migrate_ui\Form\Import;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The generic CSV import reports a missing ID column, not a duplicated one.
 *
 * Redmine #73245: same defect as in DynamicImportExecute, in Import.
 *
 * @coversDefaultClass \Drupal\vactory_migrate_ui\Form\Import
 * @group vactory_migrate_ui
 */
#[RunTestsInSeparateProcesses]
class ImportIdColumnTest extends KernelTestBase {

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
    'vactory_migrate_ui',
  ];

  /**
   * The name of the test migration config.
   *
   * @var string
   */
  protected string $migrationConfig = 'migrate_plus.migration.import_id_column_test';

  /**
   * The CSV file uploaded by the test.
   *
   * @var string
   */
  protected string $csvPath;

  /**
   * The CSV source of the test migration.
   *
   * @var string
   */
  protected string $sourcePath;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->config('vactory_migrate.settings')->set('delimiter', ',')->save();
    $this->sourcePath = tempnam(sys_get_temp_dir(), 'imp') . '.csv';
    file_put_contents($this->sourcePath, "id,title,body\n1,Hello,First\n");
    $this->config($this->migrationConfig)
      ->set('id', 'import_id_column_test')
      ->set('label', 'Import ID column test')
      ->set('source', [
        'plugin' => 'csv',
        'path' => $this->sourcePath,
        'ids' => ['id'],
      ])
      ->save();
    $this->csvPath = tempnam(sys_get_temp_dir(), 'imp') . '.csv';
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ([$this->csvPath, $this->sourcePath] as $path) {
      if (file_exists($path)) {
        unlink($path);
      }
    }
    parent::tearDown();
  }

  /**
   * Runs the upload validation with the given CSV content.
   *
   * @param string $content
   *   The CSV content to upload.
   *
   * @return \Drupal\Core\Form\FormState
   *   The form state after the validation.
   */
  protected function validateUpload(string $content): FormState {
    file_put_contents($this->csvPath, $content);
    $file = File::create(['uri' => $this->csvPath]);
    $file->save();

    $form_state = (new FormState())
      ->setTriggeringElement(['#name' => 'op'])
      ->setValue('migration', $this->migrationConfig)
      ->setValue('csv', [$file->id()]);
    $form = [];
    $warnings = [];
    set_error_handler(function ($number, $message) use (&$warnings) {
      if ($number === E_WARNING) {
        $warnings[] = $message;
      }
      return TRUE;
    });
    try {
      Import::create($this->container)->validateForm($form, $form_state);
    }
    finally {
      restore_error_handler();
    }
    $this->assertSame([], $warnings, 'No PHP warning is emitted during the validation.');
    return $form_state;
  }

  /**
   * A CSV without the ID column gets a clear error, not a duplicated ID one.
   *
   * @covers ::validateForm
   */
  public function testGenericFormMissingIdColumn(): void {
    $form_state = $this->validateUpload("title,body\nHello,First\n");

    $errors = $form_state->getErrors();
    $message = (string) $errors['csv'];
    $this->assertArrayHasKey('csv', $errors);
    $this->assertStringContainsString('does not contain the ID column', $message);
    $this->assertStringContainsString('id', $message);
    $this->assertStringNotContainsString('duplicated ID', $message);
  }

  /**
   * An empty file gets the same clear error: it has no header to read.
   *
   * @covers ::validateForm
   */
  public function testGenericFormEmptyFile(): void {
    $errors = $this->validateUpload('')->getErrors();

    $this->assertArrayHasKey('csv', $errors);
    $this->assertStringContainsString('does not contain the ID column', (string) $errors['csv']);
  }

  /**
   * A CSV with the ID column and no duplicate passes the ID checks.
   *
   * @covers ::validateForm
   */
  public function testGenericFormIdColumnWithoutDuplicate(): void {
    $form_state = $this->validateUpload("id,title,body\n1,Hello,First\n");

    $this->assertSame([], $form_state->getErrors());
  }

  /**
   * A duplicated ID gets the duplicated ID error, not the missing column one.
   *
   * @covers ::validateForm
   */
  public function testGenericFormDuplicatedId(): void {
    $form_state = $this->validateUpload("id,title,body\n1,Hello,First\n1,Plain,Second\n");

    $errors = $form_state->getErrors();
    $message = (string) $errors['csv'];
    $this->assertCount(1, $errors, 'One error is set on the csv field.');
    $this->assertStringContainsString('CSV contains duplicated ID', $message);
    $this->assertStringContainsString('1', $message);
    $this->assertStringNotContainsString('does not contain the ID column', $message);
  }

}
