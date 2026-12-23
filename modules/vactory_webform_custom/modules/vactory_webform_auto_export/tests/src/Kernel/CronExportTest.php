<?php

namespace Drupal\Tests\vactory_webform_auto_export\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Hook\Attribute\LegacyRequirementsHook;
use Drupal\KernelTests\KernelTestBase;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use phpseclib\Net\SFTP;

/**
 * The automatic export runs by the cron, as the anonymous user.
 *
 * Until 3.4.1 (Redmine #73173), the exporter checked the access of the
 * current user, the anonymous user of the cron: it found no submission and
 * exported nothing. The settings of an export had no schema, and
 * hook_requirements() was not marked for Drupal 11.3.
 *
 * @group vactory_webform_auto_export
 */
#[RunTestsInSeparateProcesses]
class CronExportTest extends KernelTestBase {

  /**
   * The config of the export of the "export_test" webform.
   */
  const CONFIG = 'vactory_webform_auto_export.config.export_test';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'file',
    'webform',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setInstallProfile('vactory_starter_kit');
    $this->enableModules(['vactory_webform_custom', 'vactory_webform_auto_export']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('webform_submission');
    $this->installSchema('webform', ['webform']);
    $this->installSchema('vactory_webform_auto_export', ['webform_auto_exports']);
    $this->installConfig(['system', 'webform']);

    Webform::create([
      'id' => 'export_test',
      'title' => 'Export test',
      'elements' => "name:\n  '#type': textfield\n  '#title': Name\n",
    ])->save();
    WebformSubmission::create(['webform_id' => 'export_test', 'data' => ['name' => 'Exported value']])->save();
  }

  /**
   * Saves the settings of an export through the submit of the export form.
   *
   * @param array $values
   *   The values of the form that differ from the defaults.
   */
  protected function submitExportForm(array $values = []): void {
    $form_state = new FormState();
    $form_state->setValues($values + [
      'enable_auto_export' => 1,
      'enable_sftp' => 1,
      'sftp_host' => '127.0.0.1',
      'sftp_username' => 'export',
      'sftp_password' => '',
      'sftp_destination' => '.',
      'enable_email' => 0,
      'email' => '',
      'email_subject' => 'Results',
      'email_body' => ['value' => '<p>Results</p>', 'format' => 'plain_text'],
      'records_from' => 'everything',
      'cutoff_time' => '00:00:00',
      'frequency' => 'daily',
      'start_now' => 1,
      'first_run_date' => '',
      'first_run_time_h' => '00',
      'first_run_time_m' => '00',
      'never_end' => 1,
      'no_runs_after_date' => '',
      'no_runs_after_time_h' => '00',
      'no_runs_after_time_m' => '00',
      'delimiter_single' => ',',
      'delimiter_multiple' => ';',
      'excluded_columns' => [],
    ]);
    $form = ['export' => ['columns' => ['excluded_columns' => ['#webform_id' => 'export_test']]]];
    vactory_webform_auto_export_update_csv_export_settings($form, $form_state);
  }

  /**
   * The cron, run as the anonymous user, exports and uploads the results.
   */
  public function testCronExportsAsAnonymous(): void {
    require_once dirname(__DIR__, 2) . '/fixtures/RecordingSftp.php';
    SFTP::$logins = [];
    $this->submitExportForm();
    $this->assertTrue($this->container->get('current_user')->isAnonymous());

    vactory_webform_auto_export_cron();

    $this->assertSame([['127.0.0.1', 'export', '']], SFTP::$logins);
    $exporter = $this->container->get('webform_submission.exporter');
    $exporter->setWebform(Webform::load('export_test'));
    $this->assertStringContainsString('Exported value', file_get_contents($exporter->getExportFilePath()));
  }

  /**
   * The settings of an export follow their schema, saved once each.
   */
  public function testSettingsSchema(): void {
    // The strict config schema of the test fails a save without schema.
    $this->submitExportForm();
    $this->submitExportForm(['enable_auto_export' => '0', 'start_now' => '1']);
    $config = $this->config(self::CONFIG);
    $this->assertSame(0, $config->get('enable_auto_export'));
    $this->assertSame(1, $config->get('start_now'));
    $this->assertSame(['vactory_webform_auto_export'], $config->get('dependencies.enforced.module'));
  }

  /**
   * Returns the requirements of the status report.
   *
   * @return array
   *   The requirements, by key.
   */
  protected function listRequirements(): array {
    // The system module reads the info of the install profile, which a kernel
    // test does not install.
    $this->setInstallProfile('');
    return $this->container->get('system.manager')->listRequirements();
  }

  /**
   * The status report warning comes from hook_runtime_requirements().
   */
  public function testStatusReport(): void {
    $module_handler = $this->container->get('module_handler');
    $module_handler->loadInclude('vactory_webform_auto_export', 'install');
    // Drupal 11.3 and later run the OOP hook, not the marked legacy one.
    if (version_compare(\Drupal::VERSION, '11.3', '>=')) {
      $this->assertTrue($module_handler->hasImplementations('runtime_requirements', 'vactory_webform_auto_export'));
      $legacy = new \ReflectionFunction('vactory_webform_auto_export_requirements');
      $this->assertNotEmpty($legacy->getAttributes(LegacyRequirementsHook::class));
    }
    $requirements = $this->listRequirements();
    if (class_exists('phpseclib3\Net\SFTP') || class_exists('phpseclib\Net\SFTP')) {
      $this->assertArrayNotHasKey('vactory_webform_auto_export_dependencies', $requirements);
    }
    else {
      $requirement = $requirements['vactory_webform_auto_export_dependencies'];
      $this->assertEquals('Vactory Webform Auto Exports', (string) $requirement['title']);
      $this->assertStringContainsString('composer require phpseclib/phpseclib:^3.0', (string) $requirement['description']);
    }
  }

  /**
   * With phpseclib 3, the status report has no phpseclib warning.
   *
   * The warning checked phpseclib 2 only (Redmine #71572).
   */
  public function testStatusReportWithPhpseclib3(): void {
    if (class_exists('phpseclib\Net\SFTP')) {
      $this->markTestSkipped('phpseclib 2 is installed.');
    }
    if (!class_exists('phpseclib3\Net\SFTP')) {
      require_once dirname(__DIR__, 2) . '/fixtures/phpseclib3/SFTP.php';
    }
    $requirements = $this->listRequirements();
    $this->assertArrayNotHasKey('vactory_webform_auto_export_dependencies', $requirements);
  }

}
