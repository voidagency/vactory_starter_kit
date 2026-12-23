<?php

namespace Drupal\Tests\vactory_user\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Login_with_username is turned on when email_registration is installed.
 *
 * Covers both orders of a site install: email_registration installed after
 * vactory_user, and vactory_user installed after email_registration (the
 * order of the profile). Modules are installed by the module installer, as
 * drush en and the site install do. Redmine #72633.
 *
 * @group vactory_user
 */
#[RunTestsInSeparateProcesses]
class LoginWithUsernameSettingTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // vactory_user lives in the profile: it is only found when the profile is
    // the install profile.
    $this->setInstallProfile('vactory_starter_kit');
  }

  /**
   * Installs modules as drush en does.
   */
  private function install(array $modules): void {
    $this->container->get('module_installer')->install($modules);
    $this->container = \Drupal::getContainer();
  }

  /**
   * Value of the setting in the active config.
   */
  private function loginWithUsername(): mixed {
    return $this->config('email_registration.settings')->get('login_with_username');
  }

  /**
   * Email_registration installed after vactory_user.
   */
  public function testEmailRegistrationInstalledAfterVactoryUser(): void {
    $this->install(['vactory_user']);
    $this->install(['email_registration']);
    $this->assertTrue($this->loginWithUsername());
  }

  /**
   * Vactory_user installed after email_registration (order of the profile).
   */
  public function testVactoryUserInstalledAfterEmailRegistration(): void {
    $this->install(['email_registration']);
    $this->assertFalse($this->loginWithUsername(), 'Default of email_registration.');
    $this->install(['vactory_user']);
    $this->assertTrue($this->loginWithUsername());
  }

  /**
   * Email_registration_username keeps the setting off.
   */
  public function testEmailRegistrationUsernameKeepsItOff(): void {
    $this->install(['vactory_user']);
    $this->install(['email_registration', 'email_registration_username']);
    $this->assertFalse($this->loginWithUsername());
  }

}
