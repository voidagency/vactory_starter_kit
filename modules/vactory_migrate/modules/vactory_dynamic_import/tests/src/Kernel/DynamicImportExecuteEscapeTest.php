<?php

declare(strict_types=1);

namespace Drupal\Tests\vactory_dynamic_import\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vactory_core\Unit\CsvEscapeArgumentTest;
use Drupal\vactory_dynamic_import\Form\DynamicImportExecute;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The header trim reads and writes a CSV file with the same escape character.
 *
 * Redmine #73244: since PHP 8.4, fgetcsv() and fputcsv() raise a deprecation
 * when $escape is not passed. The header trim reads and rewrites the file
 * with the backslash escape, the current default, so the content read back
 * after the rewrite stays aligned with what was written.
 *
 * @coversDefaultClass \Drupal\vactory_dynamic_import\Form\DynamicImportExecute
 * @group vactory_dynamic_import
 */
#[RunTestsInSeparateProcesses]
class DynamicImportExecuteEscapeTest extends KernelTestBase {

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
   * The CSV file trimmed by the test.
   *
   * @var string
   */
  protected string $csvPath;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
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
   * The trimmed file reads back with its quotes and backslashes intact.
   *
   * @covers ::trimCsvHeader
   */
  public function testTrimCsvHeaderKeepsEscapedContent(): void {
    file_put_contents($this->csvPath, " id ; title \n1;He said \"hi\"\n2;C:\\path\n");

    $form = new DynamicImportExecute();
    $method = new \ReflectionMethod(DynamicImportExecute::class, 'trimCsvHeader');
    $method->setAccessible(TRUE);
    $method->invoke($form, $this->csvPath, ';');

    $handle = fopen($this->csvPath, 'r');
    $rows = [];
    while (($row = fgetcsv($handle, NULL, ';', '"', '\\')) !== FALSE) {
      $rows[] = $row;
    }
    fclose($handle);

    $this->assertSame([
      ['id', 'title'],
      ['1', 'He said "hi"'],
      ['2', 'C:\path'],
    ], $rows, 'The header is trimmed and the values, quotes and backslashes included, read back unchanged.');

    $reflection = new \ReflectionMethod(DynamicImportExecute::class, 'trimCsvHeader');
    $source = "<?php\n" . implode('', array_slice(file($reflection->getFileName()), $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));
    $this->assertStringContainsString('fgetcsv', $source, 'The excerpt holds the CSV calls of the method.');
    $this->assertSame([], CsvEscapeArgumentTest::findOffenders($source), 'trimCsvHeader() reads and writes with the backslash escape passed explicitly.');
  }

}
