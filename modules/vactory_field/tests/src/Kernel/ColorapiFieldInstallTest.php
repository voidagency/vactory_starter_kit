<?php

namespace Drupal\Tests\vactory_field\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\field\Entity\FieldStorageConfig;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Color fields install together with colorapi (Redmine #72199).
 *
 * Since Drupal 11.1, the installer and ModuleInstaller::install() install
 * several modules per call: field types are discovered before
 * colorapi.settings exists, and colorapi_field_info_alter() then drops
 * colorapi_color_field. Without the colorapi patch of the profile
 * (drupal.org #3274811), these definitions stay cached when the settings are
 * installed, and the color field storages of the modules installed with
 * colorapi fail: "drush site-install vactory_starter_kit" stopped on Drupal
 * 11.4 ("The colorapi_color_field plugin does not exist").
 *
 * @group vactory_field
 */
#[RunTestsInSeparateProcesses]
class ColorapiFieldInstallTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'entity_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The test module is in the profile: discovered with the profile only.
    $this->setInstallProfile('vactory_starter_kit');
    $this->installEntitySchema('user');
    $this->installEntitySchema('entity_test');
  }

  /**
   * Field types discovered before colorapi.settings are refreshed after it.
   *
   * Same order as ModuleInstaller::doInstall() for a group of modules: the
   * module is enabled, field types are discovered, then its default config is
   * installed. Fails on Drupal 10 and 11 without the patch.
   */
  public function testFieldTypeRediscoveredWhenSettingsAreInstalled(): void {
    $this->enableModules(['colorapi']);
    $field_types = $this->container->get('plugin.manager.field.field_type');
    $this->assertFalse($field_types->hasDefinition('colorapi_color_field'), 'Without colorapi.settings, colorapi drops its field type.');

    $this->installConfig(['colorapi']);

    $this->assertTrue($field_types->hasDefinition('colorapi_color_field'));
  }

  /**
   * A module shipping a color field storage installs in one call with colorapi.
   *
   * The path of "drush site-install" (install_profile_modules()). It installs
   * the two modules in one group, and fails without the patch, since Drupal
   * 11.1 only: Drupal 10 installs one module at a time.
   */
  public function testColorFieldStorageInstallsWithColorapi(): void {
    $this->container->get('module_installer')->install(['vactory_field_colorapi_test']);

    $storage = FieldStorageConfig::load('entity_test.field_test_color');
    $this->assertNotNull($storage);
    $this->assertSame('colorapi_color_field', $storage->getType());
  }

}
