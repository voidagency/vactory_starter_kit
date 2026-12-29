<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;

/**
 * No module of the profile requires JSON:API without using it.
 *
 * A module that requires jsonapi, or a contrib module that requires it
 * (jsonapi_extras, jsonapi_defaults…), enables JSON:API on every site that
 * installs it, with or without a decoupled front. Content modules required
 * jsonapi_extras only because they ship a JSON:API resource config in
 * config/install (Redmine #72980): that config goes in config/optional, which
 * Drupal installs once jsonapi_extras is there.
 *
 * vactory_decoupled and its submodules are allowed. Other modules whose code
 * uses the API are listed, each with its reason, in
 * tests/fixtures/jsonapi-dependency-allowed.txt.
 *
 * @group vactory_core
 * @group dependencies
 */
class JsonApiDependencyTest extends UnitTestCase {

  /**
   * Info files of the modules, by module name.
   *
   * @var array<string, array{path: string, info: array}>
   */
  private array $modules = [];

  /**
   * Modules of the profile outside the list that require JSON:API.
   */
  public function testNoUndeclaredJsonApiDependency(): void {
    $profile = dirname(__DIR__, 5);
    foreach ([$this->root . '/core/modules', $this->root . '/modules', $profile . '/modules'] as $dir) {
      $this->scanModules($dir);
    }
    $this->assertArrayHasKey('jsonapi_extras', $this->modules, 'Contrib modules not found under ' . $this->root . '/modules.');

    $allowed = self::allowedModules();
    $found = [];
    $listed = [];
    foreach ($this->modules as $name => $module) {
      if (!str_starts_with($module['path'], $profile . '/') || str_starts_with($module['path'] . '/', $profile . '/modules/vactory_decoupled/')) {
        continue;
      }
      $requires = array_values(array_filter(
        self::dependencies($module['info']),
        fn(string $dependency) => !$this->isProfileModule($dependency, $profile) && in_array('jsonapi', $this->dependencyClosure($dependency), TRUE),
      ));
      if (!$requires) {
        continue;
      }
      if (isset($allowed[$name])) {
        $listed[] = $name;
        continue;
      }
      $found[] = $name . ' | ' . implode(', ', $requires);
    }

    $this->assertSame([], $found, 'Modules of the profile that require JSON:API: move their JSON:API resource config to config/optional and remove the dependency, or, when their code uses the API, list them with the reason in tests/fixtures/jsonapi-dependency-allowed.txt.');
    $this->assertSame([], array_values(array_diff(array_keys($allowed), $listed)), 'Modules listed in tests/fixtures/jsonapi-dependency-allowed.txt that no longer require JSON:API: remove their line.');
  }

  /**
   * The modules allowed to require JSON:API, with their reason.
   *
   * @return array<string, string>
   *   Reasons, keyed by module name.
   */
  public static function allowedModules(): array {
    $allowed = [];
    foreach (file(dirname(__DIR__, 2) . '/fixtures/jsonapi-dependency-allowed.txt', FILE_IGNORE_NEW_LINES) as $line) {
      if (trim($line) === '' || str_starts_with($line, '#')) {
        continue;
      }
      [$module, $reason] = array_map('trim', explode('|', $line, 2)) + [1 => ''];
      $allowed[$module] = $reason;
    }
    return $allowed;
  }

  /**
   * Returns the modules an info file declares.
   *
   * @return string[]
   *   Module names: "project:module (>=1.0)" gives "module".
   */
  private static function dependencies(array $info): array {
    $names = [];
    foreach ((array) ($info['dependencies'] ?? []) as $dependency) {
      $parts = explode(':', $dependency);
      $names[] = trim(explode(' ', trim(end($parts)))[0]);
    }
    return $names;
  }

  /**
   * Whether a module is a module of the profile.
   *
   * Such a dependency is checked with that module, or allowed with it.
   */
  private function isProfileModule(string $name, string $profile): bool {
    return isset($this->modules[$name]) && str_starts_with($this->modules[$name]['path'], $profile . '/');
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
      array_push($todo, ...self::dependencies($this->modules[$module]['info'] ?? []));
    }
    return array_keys($seen);
  }

  /**
   * Records the modules under a directory.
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
      if (($info['type'] ?? '') === 'module' && !isset($this->modules[$name])) {
        $this->modules[$name] = ['path' => $file->getPath(), 'info' => $info];
      }
    }
  }

}
