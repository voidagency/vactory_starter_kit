<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use Drupal\user\UserInterface;

/**
 * A new installation of the profile lets administrators only create accounts.
 *
 * The profile ships user.settings:register as "admin_only". A site that wants
 * visitors to register opens it in its own settings (Redmine #73386). The
 * installed site is checked by NewSiteRegistrationSettingTest (ExistingSite).
 *
 * @see \Drupal\Tests\vactory_core\ExistingSite\NewSiteRegistrationSettingTest
 *
 * @group vactory_core
 */
class RegistrationDefaultTest extends UnitTestCase {

  /**
   * Root of the profile.
   */
  protected function profileRoot(): string {
    return dirname(__DIR__, 5);
  }

  /**
   * The shipped user.settings lets administrators only create accounts.
   */
  public function testShippedRegistrationIsAdministratorsOnly(): void {
    $settings = Yaml::decode(file_get_contents($this->profileRoot() . '/config/install/user.settings.yml'));
    $this->assertSame(UserInterface::REGISTER_ADMINISTRATORS_ONLY, $settings['register']);
  }

}
