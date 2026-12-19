<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;

/**
 * Each JSON:API resource config of config/install has its dependencies met.
 *
 * A module installs its config/install files only when their dependencies are
 * there: otherwise UnmetDependenciesException, and the install fails. A
 * jsonapi_resource_config depends on the module (or the bundle config) that
 * provides its entity type. When that module is not a dependency, direct or
 * transitive, of the module that ships the file, the install works only if
 * the module happens to be installed before: "drush site-install" of the
 * profile broke when a new contrib release changed the install order
 * (captcha after vactory_decoupled, Redmine #72742). Such a file goes in
 * config/optional: Drupal installs it once its dependencies are met.
 *
 * @group vactory_core
 */
class ResourceConfigInstallDependencyTest extends UnitTestCase {

  /**
   * Info files of the modules, by module name.
   *
   * @var array<string, array>
   */
  private array $modules = [];

  /**
   * Module that ships each config/install file, by config name.
   *
   * @var array<string, string[]>
   */
  private array $shippedBy = [];

  /**
   * No resource config of config/install needs a module not required.
   */
  public function testResourceConfigDependenciesAreRequired(): void {
    $profile = dirname(__DIR__, 5);
    foreach ([$this->root . '/core/modules', $this->root . '/modules', $profile . '/modules'] as $dir) {
      $this->scanModules($dir);
    }
    $this->assertArrayHasKey('captcha', $this->modules, 'Contrib modules not found under ' . $this->root . '/modules.');
    $always = array_keys(array_filter($this->modules, fn(array $module) => !empty($module['info']['required']) && str_starts_with($module['path'], $this->root . '/core/')));

    $found = [];
    $checked = 0;
    foreach ($this->modules as $name => $module) {
      if (!str_starts_with($module['path'], $profile . '/')) {
        continue;
      }
      $available = array_merge($this->dependencyClosure($name), $always, ['core']);
      foreach (glob($module['path'] . '/config/install/jsonapi_extras.jsonapi_resource_config.*.yml') as $path) {
        $checked++;
        $missing = $this->missingDependencies(Yaml::decode(file_get_contents($path)) ?: [], $available);
        if ($missing) {
          $found[] = substr($path, strlen($profile) + 1) . ' | ' . implode(', ', $missing);
        }
      }
    }
    $this->assertGreaterThan(0, $checked, 'No jsonapi_resource_config found in a config/install of the profile.');
    sort($found);
    $this->assertSame([], $found, 'jsonapi_resource_config files of config/install whose dependencies are not dependencies of the module that ships them: move them to config/optional, or declare the dependency in the .info.yml.');
  }

  /**
   * Records the modules and their config/install files under a directory.
   */
  private function scanModules(string $dir): void {
    if (!is_dir($dir)) {
      return;
    }
    $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
      new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
      fn(\SplFileInfo $file) => !in_array($file->getFilename(), ['tests', 'node_modules', 'vendor', '.git'], TRUE),
    ));
    foreach ($files as $file) {
      if (!str_ends_with($file->getFilename(), '.info.yml')) {
        continue;
      }
      $info = Yaml::decode(file_get_contents($file->getPathname())) ?: [];
      $name = $file->getBasename('.info.yml');
      if (($info['type'] ?? '') !== 'module' || isset($this->modules[$name])) {
        continue;
      }
      $this->modules[$name] = ['path' => $file->getPath(), 'info' => $info];
      foreach (glob($file->getPath() . '/config/install/*.yml') as $config) {
        $this->shippedBy[basename($config, '.yml')][] = $name;
      }
    }
  }

  /**
   * Returns a module and its dependencies, direct and transitive.
   *
   * @return string[]
   *   Module names.
   */
  private function dependencyClosure(string $name): array {
    $seen = [];
    $todo = [$name];
    while ($todo) {
      $module = array_pop($todo);
      if (isset($seen[$module])) {
        continue;
      }
      $seen[$module] = TRUE;
      foreach ((array) ($this->modules[$module]['info']['dependencies'] ?? []) as $dependency) {
        // "project:module (>=1.0)" gives "module".
        $parts = explode(':', $dependency);
        $todo[] = trim(explode(' ', trim(end($parts)))[0]);
      }
    }
    return array_keys($seen);
  }

  /**
   * Returns the dependencies of a config file that are not available.
   *
   * @return string[]
   *   Missing modules, and "config:<name> (<module>)" for a config shipped by
   *   a module that is not available.
   */
  private function missingDependencies(array $config, array $available): array {
    $dependencies = $config['dependencies'] ?? [];
    $enforced = $dependencies['enforced'] ?? [];
    $modules = array_merge($dependencies['module'] ?? [], $enforced['module'] ?? []);
    $missing = array_values(array_diff($modules, $available));
    foreach (array_merge($dependencies['config'] ?? [], $enforced['config'] ?? []) as $name) {
      $providers = $this->shippedBy[$name] ?? [];
      if ($providers && !array_intersect($providers, $available)) {
        $missing[] = 'config:' . $name . ' (' . implode('/', $providers) . ')';
      }
    }
    return $missing;
  }

}
