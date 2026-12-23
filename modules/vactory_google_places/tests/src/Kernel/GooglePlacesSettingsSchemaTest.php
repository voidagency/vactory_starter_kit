<?php

namespace Drupal\Tests\vactory_google_places\Kernel;

use Drupal\Core\Config\FileStorage;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The settings of vactory_google_places follow a schema (Redmine #73162).
 *
 * Until 3.4.1, vactory_google_places.settings had no schema: the strict
 * schema check refused the shipped config, and the countries saved by the
 * settings form were not typed.
 *
 * @group vactory_google_places
 */
#[RunTestsInSeparateProcesses]
class GooglePlacesSettingsSchemaTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The module lives in the profile: it is only discovered when the
    // profile is the install profile.
    $this->setInstallProfile('vactory_starter_kit');
    $this->enableModules(['vactory_google_places']);
  }

  /**
   * The shipped settings, then the values the form saves, follow the schema.
   *
   * The config is saved under the strict schema check of the Kernel tests,
   * as the installer and the settings form save it.
   */
  public function testSettingsFollowTheSchema(): void {
    $shipped = (new FileStorage(dirname(__DIR__, 3) . '/config/install'))->read('vactory_google_places.settings');
    $this->assertSame(['countries' => []], $shipped);
    $config = $this->config('vactory_google_places.settings');
    $config->setData($shipped + ['_core' => ['default_config_hash' => 'test']])->save();

    // SettingsForm::submitForm() saves lowercase country codes.
    $config->set('countries', ['ma', 'fr'])->save();
    $this->assertSame(['ma', 'fr'], $this->config('vactory_google_places.settings')->get('countries'));
  }

}
