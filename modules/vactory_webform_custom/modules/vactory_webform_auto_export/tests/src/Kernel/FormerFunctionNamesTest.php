<?php

namespace Drupal\Tests\vactory_webform_auto_export\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The former names of the functions still answer, deprecated.
 *
 * Until 3.4.1 (Redmine #73163), the module declared get_schedule(),
 * get_date_range(), get_frequency_unit(), get_new_date_range() and
 * update_csv_export_settings() without its prefix. They are now prefixed;
 * the former names call them and signal their use.
 *
 * @group vactory_webform_auto_export
 */
#[RunTestsInSeparateProcesses]
class FormerFunctionNamesTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setInstallProfile('vactory_starter_kit');
    $this->enableModules(['vactory_webform_auto_export']);
  }

  /**
   * A former name returns what the prefixed function returns.
   */
  public function testFormerNameCallsThePrefixedFunction(): void {
    $deprecations = [];
    set_error_handler(function (int $level, string $message) use (&$deprecations): bool {
      $deprecations[] = $message;
      return TRUE;
    }, E_USER_DEPRECATED);
    try {
      $unit = get_frequency_unit('weekly');
      $range = get_new_date_range('all', 'all', 'all');
    }
    finally {
      restore_error_handler();
    }

    $this->assertSame('week', $unit);
    $this->assertSame(vactory_webform_auto_export_get_new_date_range('all', 'all', 'all'), $range);
    $this->assertSame([
      'get_frequency_unit() is deprecated in vactory_starter_kit:3.4.2 and is removed from vactory_starter_kit:4.0.0. Use vactory_webform_auto_export_get_frequency_unit() instead. See https://github.com/voidagency/vactory_starter_kit/blob/3.x/CHANGELOG.md',
      'get_new_date_range() is deprecated in vactory_starter_kit:3.4.2 and is removed from vactory_starter_kit:4.0.0. Use vactory_webform_auto_export_get_new_date_range() instead. See https://github.com/voidagency/vactory_starter_kit/blob/3.x/CHANGELOG.md',
    ], $deprecations);
    // The submit handler of the export form has the prefixed name.
    $this->assertTrue(function_exists('vactory_webform_auto_export_update_csv_export_settings'));
    $this->assertTrue(function_exists('update_csv_export_settings'));
  }

}
