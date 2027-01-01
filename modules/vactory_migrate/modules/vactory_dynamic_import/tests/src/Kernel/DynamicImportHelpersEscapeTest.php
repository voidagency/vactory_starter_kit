<?php

declare(strict_types=1);

namespace Drupal\Tests\vactory_dynamic_import\Kernel;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityFieldManager;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vactory_core\Unit\CsvEscapeArgumentTest;
use Drupal\vactory_dynamic_import\Service\DynamicImportHelpers;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The generated CSV file reads back with the values written.
 *
 * Redmine #73244: since PHP 8.4, fputcsv() raises a deprecation when
 * $escape is not passed. The file is written with the backslash escape, the
 * current default, so the rows read back stay aligned with the values
 * written, quotes and backslashes included.
 *
 * @coversDefaultClass \Drupal\vactory_dynamic_import\Service\DynamicImportHelpers
 * @group vactory_dynamic_import
 */
#[RunTestsInSeparateProcesses]
class DynamicImportHelpersEscapeTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'file',
  ];

  /**
   * The CSV file written by the test.
   *
   * @var string
   */
  protected string $csvPath;

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (isset($this->csvPath) && file_exists($this->csvPath)) {
      unlink($this->csvPath);
    }
    parent::tearDown();
  }

  /**
   * The written file reads back with its quotes and backslashes intact.
   *
   * @covers ::generateCsv
   */
  public function testGenerateCsvWritesReadableRows(): void {
    $helpers = new DynamicImportHelpers(
      $this->createMock(EntityFieldManager::class),
      $this->createMock(LanguageManagerInterface::class),
      $this->createMock(EntityTypeManagerInterface::class),
      $this->createMock(ConfigFactoryInterface::class)
    );

    $this->csvPath = $helpers->generateCsv(
      ['id', 'title'],
      [['1', 'He said "hi"'], ['2', 'C:\path']],
      'escape-test',
      ';'
    );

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
    ], $rows, 'The header and the values, quotes and backslashes included, read back unchanged.');

    $reflection = new \ReflectionMethod(DynamicImportHelpers::class, 'generateCsv');
    $source = "<?php\n" . implode('', array_slice(file($reflection->getFileName()), $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));
    $this->assertStringContainsString('fputcsv', $source, 'The excerpt holds the CSV calls of the method.');
    $this->assertSame([], CsvEscapeArgumentTest::findOffenders($source), 'generateCsv() writes with the backslash escape passed explicitly.');
  }

}
