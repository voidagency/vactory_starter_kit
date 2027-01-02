<?php

namespace Drupal\Tests\vactory_migrate_plugin\Unit;

use Drupal\Tests\vactory_core\Unit\CsvEscapeArgumentTest;
use Drupal\Tests\UnitTestCase;
use Drupal\vactory_migrate_plugin\Form\VactoryMigratePluginForm;

/**
 * The CSV header is read and combined with itself.
 *
 * Redmine #73244: since PHP 8.4, fgetcsv() raises a deprecation when
 * $escape is not passed. The header is read with the backslash escape, the
 * current default, so the header the form combines with itself stays the
 * one written in the file.
 *
 * @group vactory_migrate_plugin
 */
class VactoryMigratePluginFormCsvHeaderTest extends UnitTestCase {

  /**
   * The CSV file read by the test.
   *
   * @var string
   */
  protected string $csvPath;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->csvPath = tempnam(sys_get_temp_dir(), 'vmp') . '.csv';
    file_put_contents($this->csvPath, "id;title\n1;Hello\n");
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
   * The header of the file is returned, combined with itself.
   */
  public function testGetCsvHeader(): void {
    $form = new VactoryMigratePluginForm();
    $this->assertSame(
      ['id' => 'id', 'title' => 'title'],
      $form->getCsvHeader($this->csvPath, ';'),
      'The header fields are read and combined with themselves.'
    );

    $reflection = new \ReflectionMethod(VactoryMigratePluginForm::class, 'getCsvHeader');
    $source = "<?php\n" . implode('', array_slice(file($reflection->getFileName()), $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));
    $this->assertStringContainsString('fgetcsv', $source, 'The excerpt holds the CSV calls of the method.');
    $this->assertSame([], CsvEscapeArgumentTest::findOffenders($source), 'getCsvHeader() reads with the backslash escape passed explicitly.');
  }

}
