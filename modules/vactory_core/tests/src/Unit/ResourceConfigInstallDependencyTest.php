<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;

/**
 * Each config/install file of the profile has its dependencies met.
 *
 * A module installs its config/install files only when their dependencies are
 * there: otherwise UnmetDependenciesException, and the install fails. When a
 * module (or the module that ships a config) a file depends on is not a
 * dependency, direct or transitive, of the module that ships the file, the
 * install works only if that module happens to be installed before: "drush
 * site-install" of the profile broke when a new contrib release changed the
 * install order (captcha after vactory_decoupled, Redmine #72742), and
 * "drush en" of the module alone fails (Redmine #72980). The extension that
 * provides the config (first part of its name, "entityqueue" for
 * entityqueue.entity_queue.*) counts too. Declare the dependency in the
 * .info.yml, or move an accessory file to config/optional: Drupal installs it
 * once its dependencies are met.
 *
 * The config/install of the profile itself is checked against the modules the
 * profile installs. A config/install file of a module cannot depend on a
 * config shipped only by the config/install of the profile (view mode
 * node.card, roles...): ship that config with a module the module requires,
 * or move the file to config/optional (Redmine #73043). Nor on a theme, which
 * a module cannot require (Redmine #71392).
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
   * Modules that ship each config/install file, by config name.
   *
   * @var array<string, string[]>
   */
  private array $shippedBy = [];

  /**
   * Modules that ship each config/optional file, by config name.
   *
   * @var array<string, string[]>
   */
  private array $optionalBy = [];

  /**
   * Config names of the config/install of the profile, as keys.
   *
   * @var array<string, true>
   */
  private array $profileShipped = [];

  /**
   * No config/install file of the profile needs a module not required.
   */
  public function testConfigInstallDependenciesAreRequired(): void {
    $profile = dirname(__DIR__, 5);
    foreach ([$this->root . '/core/modules', $this->root . '/modules', $profile . '/modules'] as $dir) {
      $this->scanModules($dir);
    }
    $this->assertArrayHasKey('captcha', $this->modules, 'Contrib modules not found under ' . $this->root . '/modules.');
    foreach (glob($profile . '/config/install/*.yml') as $config) {
      $this->profileShipped[basename($config, '.yml')] = TRUE;
    }
    $always = array_keys(array_filter($this->modules, fn(array $module) => !empty($module['info']['required']) && str_starts_with($module['path'], $this->root . '/core/')));

    $found = [];
    $checked = 0;
    foreach ($this->modules as $name => $module) {
      if (!str_starts_with($module['path'], $profile . '/')) {
        continue;
      }
      $available = array_merge($this->dependencyClosure([$name]), $always, ['core']);
      $found = array_merge($found, $this->check($name, $module['path'], $profile, $available, $checked));
    }
    $info = Yaml::decode(file_get_contents($profile . '/vactory_starter_kit.info.yml')) ?: [];
    $roots = array_merge((array) ($info['install'] ?? []), (array) ($info['dependencies'] ?? []));
    $available = array_merge($this->dependencyClosure($roots), $always, ['core', 'vactory_starter_kit']);
    $found = array_merge($found, $this->check('vactory_starter_kit', $profile, $profile, $available, $checked));

    $this->assertGreaterThan(500, $checked, 'Too few config/install files found in the profile.');
    sort($found);
    $this->assertSame([], $found, count($found) . ' config/install files whose dependencies (module, provider of the config, or module that ships a config) are not dependencies of the module that ships them: declare the dependency in the .info.yml, or move the file to config/optional.');
  }

  /**
   * Returns the config/install files of an extension with unmet dependencies.
   *
   * @return string[]
   *   Lines "path | missing dependencies", the path relative to the profile.
   */
  private function check(string $module, string $path, string $profile, array $available, int &$checked): array {
    $found = [];
    foreach (glob($path . '/config/install/*.yml') as $file) {
      $checked++;
      $config = Yaml::decode(file_get_contents($file)) ?: [];
      $missing = $this->missingDependencies($module, basename($file, '.yml'), $config, $available);
      if ($missing) {
        $found[] = substr($file, strlen($profile) + 1) . ' | ' . implode(', ', $missing);
      }
    }
    return $found;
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
      foreach (glob($file->getPath() . '/config/optional/*.yml') as $config) {
        $this->optionalBy[basename($config, '.yml')][] = $name;
      }
    }
  }

  /**
   * Returns modules and their dependencies, direct and transitive.
   *
   * @return string[]
   *   Module names.
   */
  private function dependencyClosure(array $names): array {
    $seen = [];
    $todo = $names;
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
   *   Missing modules, "theme:<theme>" for a theme, "provider:<module>" for
   *   the module that provides the config (first part of its name), and
   *   "config:<name> (<module>)" for a config shipped by a module that is not
   *   available, shipped only by the config/install of the profile, or
   *   shipped only in the config/optional of the module itself.
   */
  private function missingDependencies(string $module, string $name, array $config, array $available): array {
    $dependencies = $config['dependencies'] ?? [];
    $enforced = $dependencies['enforced'] ?? [];
    $modules = array_unique(array_merge($dependencies['module'] ?? [], $enforced['module'] ?? []));
    $missing = array_values(array_diff($modules, $available));
    if ($module !== 'vactory_starter_kit') {
      // A module cannot require a theme: config that depends on one (block
      // placed in a theme, responsive image style on its breakpoints) waits
      // in config/optional for the theme (Redmine #71392).
      foreach (array_unique(array_merge($dependencies['theme'] ?? [], $enforced['theme'] ?? [])) as $theme) {
        $missing[] = 'theme:' . $theme;
      }
    }
    $provider = explode('.', $name)[0];
    if (isset($this->modules[$provider]) && !in_array($provider, $available, TRUE) && !in_array($provider, $modules, TRUE)) {
      $missing[] = 'provider:' . $provider;
    }
    foreach (array_unique(array_merge($dependencies['config'] ?? [], $enforced['config'] ?? [])) as $dependency) {
      $providers = $this->shippedBy[$dependency] ?? [];
      if ($providers && !array_intersect($providers, $available)) {
        $missing[] = 'config:' . $dependency . ' (' . implode('/', $providers) . ')';
      }
      elseif (!$providers && $module !== 'vactory_starter_kit' && isset($this->profileShipped[$dependency])) {
        // Shipped by the profile only: missing where a project enables the
        // module without that config, or in a site of another profile
        // (Redmine #73043).
        $missing[] = 'config:' . $dependency . ' (config/install of the profile)';
      }
      elseif (!$providers && ($this->optionalBy[$dependency] ?? []) === [$module]) {
        // The config/optional of a module is installed after its
        // config/install: a file of config/install cannot depend on it.
        $missing[] = 'config:' . $dependency . ' (config/optional of ' . $module . ')';
      }
    }
    return $missing;
  }

}
