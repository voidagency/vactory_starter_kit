<?php

declare(strict_types=1);

namespace Drupal\Tests\vactory_dynamic_import\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\vactory_dynamic_import\Form\DynamicImportExecute;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The upload check reports a missing ID column instead of a duplicated one.
 *
 * Redmine #73245: when the CSV has no ID column, isColumnDuplicated() returned
 * FALSE, the form read an array offset on FALSE (PHP warning) and showed
 * "CSV contains duplicated ID" with an empty value.
 *
 * @coversDefaultClass \Drupal\vactory_dynamic_import\Form\DynamicImportExecute
 * @group vactory_dynamic_import
 */
#[RunTestsInSeparateProcesses]
class DynamicImportExecuteIdColumnTest extends KernelTestBase {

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
    $this->config('vactory_migrate.settings')->set('delimiter', ',')->save();
    $this->config('migrate_plus.migration.vdi_id_column_test')
      ->set('id', 'vdi_id_column_test')
      ->set('label', 'VDI ID column test')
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
      ->setValue('migration', 'migrate_plus.migration.vdi_id_column_test')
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
      DynamicImportExecute::create($this->container)->validateForm($form, $form_state);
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
  public function testMissingIdColumn(): void {
    $form_state = $this->validateUpload("title,body\nHello,First\nPlain,Second\n");

    $errors = $form_state->getErrors();
    $message = (string) $errors['csv'];
    $this->assertCount(1, $errors, 'One error is set on the csv field.');
    $this->assertStringContainsString('does not contain the ID column', $message);
    $this->assertStringContainsString('id', $message);
    $this->assertStringNotContainsString('duplicated ID', $message);
  }

  /**
   * A CSV with the ID column and no duplicate passes the ID checks.
   *
   * @covers ::validateForm
   */
  public function testIdColumnWithoutDuplicate(): void {
    $form_state = $this->validateUpload("id,title,body\n1,Hello,First\n2,Plain,Second\n");

    $this->assertSame([], $form_state->getErrors());

    // The same header with a duplicated ID reaches the duplicated ID check:
    // the ID column check does not stop the validation before it.
    $form_state = $this->validateUpload("id,title,body\n1,Hello,First\n1,Plain,Second\n");
    $errors = $form_state->getErrors();
    $this->assertStringContainsString('CSV contains duplicated ID', (string) $errors['csv']);
  }

  /**
   * A duplicated ID gets the duplicated ID error, not the missing column one.
   *
   * @covers ::validateForm
   */
  public function testDuplicatedId(): void {
    $form_state = $this->validateUpload("id,title,body\n1,Hello,First\n1,Plain,Second\n");

    $errors = $form_state->getErrors();
    $message = (string) $errors['csv'];
    $this->assertCount(1, $errors, 'One error is set on the csv field.');
    $this->assertStringContainsString('CSV contains duplicated ID', $message);
    $this->assertStringContainsString('1', $message);
    $this->assertStringNotContainsString('does not contain the ID column', $message);
  }

}
