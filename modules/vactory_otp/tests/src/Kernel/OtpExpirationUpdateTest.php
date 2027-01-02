<?php

namespace Drupal\Tests\vactory_otp\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The update hook sets the validity of a code only where the site has none.
 *
 * Sites that never saved the OTP login settings had no validity: every code
 * was refused (Redmine #73621). A validity set by the site is kept.
 *
 * @group vactory_otp
 */
#[RunTestsInSeparateProcesses]
class OtpExpirationUpdateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'vactory_sms_sender',
    'vactory_otp',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('module_handler')->loadInclude('vactory_otp', 'install');
  }

  /**
   * The update is pending on a site with the previous update (drush updb).
   */
  public function testUpdatePending(): void {
    $registry = $this->container->get('update.update_hook_registry');
    $registry->setInstalledVersion('vactory_otp', 10001);
    // 10003: default mail subject, body and cooldown (Redmine #73622).
    $this->assertSame([10002, 10003], array_values(array_filter(
      $registry->getAvailableUpdates('vactory_otp'),
      fn (int $version) => $version > 10001,
    )));
  }

  /**
   * An empty validity is set to 300 seconds; the other keys are kept.
   */
  #[DataProvider('providerEmptyValues')]
  public function testEmptyExpirationIsSet(mixed $value): void {
    $this->writeSettings([
      'login_field' => 'mail',
      'email_field' => 'mail',
      'canal' => 'email',
      'expiration' => $value,
    ]);
    vactory_otp_update_10002();
    // Keys in the order of the schema.
    $this->assertSame([
      'login_field' => 'mail',
      'email_field' => 'mail',
      'expiration' => 300,
      'canal' => 'email',
    ], $this->readSettings());
  }

  /**
   * Values the site may have: none, or a field saved empty.
   */
  public static function providerEmptyValues(): array {
    return [
      'NULL' => [NULL],
      'empty string' => [''],
    ];
  }

  /**
   * Without the settings (form never saved), they are created with 300.
   */
  public function testMissingSettingsAreCreated(): void {
    $this->assertFalse($this->container->get('config.storage')->exists('vactory_otp.login_settings'));
    vactory_otp_update_10002();
    $this->assertSame(300, $this->readSettings()['expiration']);
  }

  /**
   * A validity set by the site is not changed.
   */
  public function testSetExpirationIsKept(): void {
    $this->writeSettings([
      'login_field' => 'mail',
      'canal' => 'phone',
      'phone_field' => 'field_phone',
      'expiration' => 120,
    ]);
    vactory_otp_update_10002();
    $this->assertSame([
      'login_field' => 'mail',
      'canal' => 'phone',
      'phone_field' => 'field_phone',
      'expiration' => 120,
    ], $this->readSettings());
  }

  /**
   * Writes the settings to the storage, as an older site has them.
   */
  private function writeSettings(array $data): void {
    $this->container->get('config.storage')->write('vactory_otp.login_settings', $data);
    $this->container->get('config.factory')->reset();
  }

  /**
   * The stored settings.
   */
  private function readSettings(): array {
    return $this->container->get('config.storage')->read('vactory_otp.login_settings');
  }

}
