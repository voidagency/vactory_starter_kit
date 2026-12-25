<?php

namespace Drupal\Tests\vactory_core\ExistingSite;

use Drupal\Component\Serialization\Yaml;
use Drupal\Component\Utility\Crypt;
use Drupal\user\UserInterface;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * A site installed with the profile lets administrators only create accounts.
 *
 * Reads the installed site (CI: a new installation of the profile), after
 * the config of the profile and its hook_install(): user.settings:register
 * is "admin_only" (Redmine #73386). A site installed from an older
 * user.settings of the profile (another default_config_hash), such as a
 * project site, is skipped: its setting is the choice of the project.
 *
 * @see \Drupal\Tests\vactory_core\Unit\RegistrationDefaultTest
 *
 * @group vactory_core
 */
class NewSiteRegistrationSettingTest extends ExistingSiteBase {

  /**
   * A site installed from the shipped user.settings keeps "admin_only".
   */
  public function testNewSiteRegistrationIsAdministratorsOnly(): void {
    $profile_path = \Drupal::service('extension.list.profile')->getPath('vactory_starter_kit');
    $shipped = Yaml::decode(file_get_contents(DRUPAL_ROOT . '/' . $profile_path . '/config/install/user.settings.yml'));
    $config = \Drupal::config('user.settings');
    if ($config->get('_core.default_config_hash') !== Crypt::hashBase64(serialize($shipped))) {
      $this->markTestSkipped('This site was not installed from the user.settings shipped by this version of the profile.');
    }
    $this->assertSame(UserInterface::REGISTER_ADMINISTRATORS_ONLY, $config->get('register'));
  }

}
