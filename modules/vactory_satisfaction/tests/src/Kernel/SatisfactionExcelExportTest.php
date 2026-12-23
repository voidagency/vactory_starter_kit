<?php

namespace Drupal\Tests\vactory_satisfaction\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\vactory_satisfaction\Form\VactorySatisfactionResult;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Writes the satisfaction results to an Excel file.
 *
 * Goes through phpoffice/phpspreadsheet with the version resolved by
 * composer (Redmine #72243). The export button itself sends the file and
 * ends the request (exit), so the file writing is tested on its own.
 *
 * @group vactory_satisfaction
 */
#[RunTestsInSeparateProcesses]
class SatisfactionExcelExportTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'vactory_satisfaction'];

  /**
   * The header and the rows are written in that order.
   */
  public function testWriteExcelFile(): void {
    $header = ['Page', 'Réponse', 'Date'];
    $rows = [
      ['/fr/page-a', 'Oui', '2026-12-01'],
      ['/ar/page-b', 'لا', '2026-12-02'],
    ];

    $path = VactorySatisfactionResult::create($this->container)
      ->writeExcelFile($header, $rows, 'satisfaction_data.xlsx');

    try {
      $this->assertFileExists($path);
      $read = IOFactory::load($path)->getActiveSheet()->toArray();
      $this->assertSame(array_merge([$header], $rows), $read);
    }
    finally {
      @unlink($path);
    }
  }

}
