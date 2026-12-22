<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\Component\Serialization\Yaml;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Each module of the profile installs alone, with its declared dependencies.
 *
 * Projects enable the modules of the profile one by one ("drush en",
 * Features), on sites whose other modules and config vary. A module that
 * relies on a module it does not declare, or on config shipped by the
 * profile only, installs on a site of the profile and fails elsewhere
 * (UnmetDependenciesException, missing service or entity type, error in
 * hook_install()). ResourceConfigInstallDependencyTest checks the shipped
 * config without installing; this test installs each module, as "drush en"
 * does, on a site with only the required core modules, and catches what
 * the code needs too (Redmine #71392, #73043).
 *
 * @group vactory_core
 * @group dependencies
 */
class ModuleInstallsAloneTest extends ModuleInstallTestBase {

  /**
   * The module installs with the modules it declares, and they are enabled.
   */
  #[DataProvider('modules')]
  public function testInstallsAlone(string $module, string $info_file): void {
    $this->container->get('module_installer')->install([$module]);

    $module_handler = \Drupal::moduleHandler();
    $this->assertTrue($module_handler->moduleExists($module));
    // A dependency Drupal does not read (a string and not a list) is not
    // enabled with the module.
    $info = Yaml::decode(file_get_contents($info_file)) ?: [];
    $this->assertIsArray($info['dependencies'] ?? [], 'The dependencies of ' . $module . ' are a list.');
    foreach ($info['dependencies'] ?? [] as $dependency) {
      // "project:module (>=1.0)" gives "module".
      $parts = explode(':', $dependency);
      $name = trim(explode(' ', trim(end($parts)))[0]);
      $this->assertTrue($module_handler->moduleExists($name), $name . ', declared by ' . $module . ', is enabled.');
    }
  }

}
