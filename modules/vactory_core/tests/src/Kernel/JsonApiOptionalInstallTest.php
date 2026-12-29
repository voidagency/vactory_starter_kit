<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\vactory_core\Unit\JsonApiDependencyTest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A content module installs without JSON:API; its resource config follows.
 *
 * Content modules of the profile ship a JSON:API resource config for their
 * content type. Shipped in config/install, it made them require
 * jsonapi_extras, so installing one of them ("drush en", Features) enabled
 * JSON:API on a site without a decoupled front (Redmine #72980). In
 * config/optional, the module installs alone, and Drupal installs the
 * resource config once jsonapi_extras is enabled, before or after the
 * module. Each module of the profile that ships a resource config is checked,
 * except vactory_decoupled, the modules that require it, and those listed in
 * tests/fixtures/jsonapi-dependency-allowed.txt (JsonApiDependencyTest).
 *
 * @group vactory_core
 * @group dependencies
 */
#[RunTestsInSeparateProcesses]
class JsonApiOptionalInstallTest extends ModuleInstallTestBase {

  /**
   * The module installs without JSON:API; jsonapi_extras then gets its config.
   */
  #[DataProvider('contentModules')]
  public function testInstallsWithoutJsonApi(string $module, string $info_file): void {
    $installer = $this->container->get('module_installer');
    $installer->install([$module]);
    $module_handler = \Drupal::moduleHandler();
    $this->assertTrue($module_handler->moduleExists($module));
    $this->assertFalse($module_handler->moduleExists('jsonapi'), 'Installing ' . $module . ' does not enable jsonapi.');
    $this->assertFalse($module_handler->moduleExists('jsonapi_extras'), 'Installing ' . $module . ' does not enable jsonapi_extras.');

    // Then the site enables JSON:API, as a decoupled site does: the resource
    // config of the module is installed, with the modules it depends on
    // (jsonapi_defaults, vactory_decoupled for its field enhancers…).
    $configs = self::resourceConfigs(dirname($info_file));
    $needed = ['jsonapi_extras'];
    foreach ($configs as $file) {
      $dependencies = (Yaml::decode(file_get_contents($file)) ?: [])['dependencies'] ?? [];
      $needed = array_merge($needed, $dependencies['module'] ?? [], $dependencies['enforced']['module'] ?? []);
    }
    $installer->install(array_values(array_diff(array_unique($needed), [$module])));
    foreach ($configs as $file) {
      $name = basename($file, '.yml');
      $this->assertFalse($this->config($name)->isNew(), $name . ' is installed once jsonapi_extras is enabled.');
    }
  }

  /**
   * Modules of the profile that ship a JSON:API resource config.
   *
   * @return array<string, string[]>
   *   Module name and path of its .info.yml, keyed by module name.
   */
  public static function contentModules(): array {
    $profile = dirname(__DIR__, 5);
    $modules = self::modules();
    $decoupled = array_keys(array_filter($modules, fn(array $module) => str_starts_with($module[1], $profile . '/modules/vactory_decoupled/')));
    $allowed = JsonApiDependencyTest::allowedModules();
    $content = [];
    foreach ($modules as $name => [, $info_file]) {
      if (!self::resourceConfigs(dirname($info_file)) || isset($allowed[$name]) || array_intersect(self::profileClosure($name, $modules), $decoupled)) {
        continue;
      }
      $content[$name] = $modules[$name];
    }
    return $content;
  }

  /**
   * Returns the JSON:API resource config files a module ships.
   *
   * @return string[]
   *   Paths, from config/install or config/optional.
   */
  private static function resourceConfigs(string $directory): array {
    return array_merge(
      glob($directory . '/config/install/jsonapi_extras.jsonapi_resource_config.*.yml') ?: [],
      glob($directory . '/config/optional/jsonapi_extras.jsonapi_resource_config.*.yml') ?: [],
    );
  }

  /**
   * Returns a module and the modules of the profile it requires, transitively.
   *
   * @return string[]
   *   Module names.
   */
  private static function profileClosure(string $name, array $modules): array {
    $seen = [];
    $todo = [$name];
    while ($todo) {
      $module = array_pop($todo);
      if (isset($seen[$module]) || !isset($modules[$module])) {
        continue;
      }
      $seen[$module] = TRUE;
      $info = Yaml::decode(file_get_contents($modules[$module][1])) ?: [];
      foreach ((array) ($info['dependencies'] ?? []) as $dependency) {
        // "project:module (>=1.0)" gives "module".
        $parts = explode(':', $dependency);
        $todo[] = trim(explode(' ', trim(end($parts)))[0]);
      }
    }
    return array_keys($seen);
  }

}
