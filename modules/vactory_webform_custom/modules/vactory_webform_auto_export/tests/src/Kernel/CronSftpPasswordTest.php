<?php

namespace Drupal\Tests\vactory_webform_auto_export\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use phpseclib\Net\SFTP;

/**
 * The cron reads the SFTP password through settings.php first.
 *
 * Runs hook_cron() on a due export with one submission, up to the SFTP
 * login, made on a test double of phpseclib that records the credentials.
 * Until 3.4.1 (Redmine #73163), the cron read the config only
 * (getEditable()): the password of settings.php was ignored, and a password
 * stored in the config was not signaled.
 *
 * @group vactory_webform_auto_export
 */
#[RunTestsInSeparateProcesses]
class CronSftpPasswordTest extends KernelTestBase {

  use UserCreationTrait;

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
   * The config of an export has no schema yet.
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once dirname(__DIR__, 2) . '/fixtures/RecordingSftp.php';
    SFTP::$logins = [];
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
    WebformSubmission::create(['webform_id' => 'export_test', 'data' => ['name' => 'Test']])->save();
    // The exporter lists only the submissions the current user may see: as
    // the anonymous user of a real cron run, it finds none and the cron does
    // not reach the upload (reported in Redmine #73163).
    $this->setUpCurrentUser([], ['view any webform submission']);

    $this->container->get('database')->insert('webform_auto_exports')->fields([
      'name' => 'export_test',
      'path' => '',
      'schedule_config' => json_encode([
        'cron_schedule' => '0 0 * * *',
        'frequency' => 'daily',
        'start_now' => 1,
        'first_run' => '',
        'next_run' => '',
        'never_end' => 1,
        'no_runs_after' => '',
      ]),
      'search_config' => json_encode([
        'records_from' => 'all',
        'start_date' => 'all',
        'end_date' => 'all',
        'end_time' => '00:00:00',
        'excluded_columns' => '',
      ]),
      'next_run' => time() - 60,
      'last_run' => 0,
      'enable_auto_export' => 1,
      'enable_sftp' => 1,
      'enable_email' => 0,
      'email' => '',
    ])->execute();
    $this->config(self::CONFIG)->setData([
      'enable_auto_export' => 1,
      'enable_sftp' => 1,
      'sftp_host' => '127.0.0.1',
      'sftp_username' => 'export',
      'sftp_destination' => '.',
      'delimiter_single' => ',',
      'delimiter_multiple' => ';',
    ])->save();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    unset($GLOBALS['config'][self::CONFIG]);
    parent::tearDown();
  }

  /**
   * Returns the credentials of the SFTP logins of the cron.
   */
  protected function logins(): array {
    return SFTP::$logins;
  }

  /**
   * Runs the cron, returns the deprecations it raised.
   */
  protected function runCron(): array {
    $deprecations = [];
    set_error_handler(function (int $level, string $message) use (&$deprecations): bool {
      $deprecations[] = $message;
      return TRUE;
    }, E_USER_DEPRECATED);
    try {
      vactory_webform_auto_export_cron();
    }
    finally {
      restore_error_handler();
    }
    return array_values(array_filter($deprecations, fn ($message) => str_contains($message, 'SFTP password')));
  }

  /**
   * A password stored in the config is read by the cron, deprecated.
   */
  public function testCronSignalsStoredPassword(): void {
    $this->config(self::CONFIG)->set('sftp_password', 'in-config')->save();
    $deprecations = $this->runCron();
    $this->assertSame([['127.0.0.1', 'export', 'in-config']], $this->logins());
    $this->assertCount(1, $deprecations);
    $this->assertStringContainsString('in the config ' . self::CONFIG . ' is deprecated', $deprecations[0]);
  }

  /**
   * With settings.php, the cron reads it and signals nothing.
   */
  public function testCronUsesSettings(): void {
    $this->config(self::CONFIG)->set('sftp_password', 'in-config')->save();
    $GLOBALS['config'][self::CONFIG]['sftp_password'] = 'in-settings';
    $this->container->get('config.factory')->reset(self::CONFIG);
    $this->assertSame([], $this->runCron());
    $this->assertSame([['127.0.0.1', 'export', 'in-settings']], $this->logins());
  }

}
