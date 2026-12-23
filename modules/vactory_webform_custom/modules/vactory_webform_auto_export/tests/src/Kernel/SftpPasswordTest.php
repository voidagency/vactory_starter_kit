<?php

namespace Drupal\Tests\vactory_webform_auto_export\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The SFTP password of an automatic export comes from settings.php first.
 *
 * Until 3.4.1 (Redmine #73163), the cron read the password from the config
 * of the export only (vactory_webform_auto_export.config.<webform>), which
 * the site exports with the rest of its config: a password set in
 * settings.php was ignored. The password of settings.php now comes first; a
 * password stored in the config is still read, deprecated.
 *
 * @group vactory_webform_auto_export
 */
#[RunTestsInSeparateProcesses]
class SftpPasswordTest extends KernelTestBase {

  /**
   * The config of the export of the "contact" webform.
   */
  const CONFIG = 'vactory_webform_auto_export.config.contact';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system'];

  /**
   * The config of an export has no schema yet.
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  /**
   * Deprecation messages raised during the test.
   *
   * @var string[]
   */
  protected array $deprecations = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The module lives in the profile: it is only discovered when the
    // profile is the install profile.
    $this->setInstallProfile('vactory_starter_kit');
    $this->enableModules(['vactory_webform_auto_export']);
    $this->config(self::CONFIG)->setData([
      'enable_sftp' => 1,
      'sftp_host' => 'sftp.example.com',
      'sftp_username' => 'export',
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
   * Stores a password in the config of the export.
   */
  protected function storePassword(string $password): void {
    $this->config(self::CONFIG)->set('sftp_password', $password)->save();
  }

  /**
   * Sets the password as settings.php does.
   */
  protected function setPasswordInSettings(string $password): void {
    $GLOBALS['config'][self::CONFIG]['sftp_password'] = $password;
    $this->container->get('config.factory')->reset(self::CONFIG);
  }

  /**
   * Reads the SFTP password of the export, as the cron does.
   */
  protected function password(): string {
    $this->deprecations = [];
    set_error_handler(function (int $level, string $message): bool {
      $this->deprecations[] = $message;
      return TRUE;
    }, E_USER_DEPRECATED);
    try {
      return vactory_webform_auto_export_sftp_password('contact');
    }
    finally {
      restore_error_handler();
    }
  }

  /**
   * The password of settings.php is used, even with one in the config.
   */
  public function testSettingsPasswordComesFirst(): void {
    $this->storePassword('in-config');
    $this->setPasswordInSettings('in-settings');

    $this->assertTrue(vactory_webform_auto_export_sftp_password_is_overridden('contact'));
    $this->assertSame('in-settings', $this->password());
    $this->assertSame([], $this->deprecations);
    // Nothing of settings.php reaches the stored config.
    $this->assertSame('in-config', $this->container->get('config.storage')->read(self::CONFIG)['sftp_password']);
  }

  /**
   * A password stored in the config is still read, deprecated.
   */
  public function testStoredPasswordIsDeprecated(): void {
    $this->storePassword('in-config');

    $this->assertFalse(vactory_webform_auto_export_sftp_password_is_overridden('contact'));
    $this->assertSame('in-config', $this->password());
    $this->assertCount(1, $this->deprecations);
    $this->assertStringContainsString('Storing the SFTP password of the automatic export in the config ' . self::CONFIG . ' is deprecated in vactory_starter_kit:3.4.2', $this->deprecations[0]);
  }

  /**
   * Without a password, nothing is signaled.
   */
  public function testNoPassword(): void {
    $this->assertSame('', $this->password());
    $this->assertSame([], $this->deprecations);
  }

}
