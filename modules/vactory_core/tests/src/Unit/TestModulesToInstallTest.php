<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;

/**
 * Site tests do not list modules that the profile install enables.
 *
 * The site tests of the profile (VactoryExistingSiteBase) run on the site of
 * the CI, installed with the profile. A module of the "install" list of the
 * profile, or one of its dependencies, is enabled there: listing it in
 * $modulesToInstall installs nothing and hides what the test really adds
 * (Redmine #73220).
 *
 * @group vactory_core
 */
class TestModulesToInstallTest extends UnitTestCase {

  /**
   * No $modulesToInstall names a module enabled by the profile install.
   */
  public function testNoModuleOfTheProfileInstall(): void {
    $profile = dirname(__DIR__, 5);
    $enabled = $this->profileInstallModules($profile);
    $this->assertContains('vactory_decoupled', $enabled, 'The "install" list of the profile was not read.');

    $found = [];
    $checked = 0;
    foreach ($this->testFiles($profile) as $path) {
      if (!preg_match('/\$modulesToInstall\s*=\s*\[(.*?)\];/s', file_get_contents($path), $match)) {
        continue;
      }
      $checked++;
      preg_match_all('/[\'"]([a-z0-9_]+)[\'"]/', $match[1], $modules);
      foreach (array_intersect($modules[1], $enabled) as $module) {
        $found[] = substr($path, strlen($profile) + 1) . ' | ' . $module;
      }
    }
    $this->assertGreaterThan(0, $checked, 'No $modulesToInstall found in the tests of the profile.');
    sort($found);
    $this->assertSame([], $found, 'Modules enabled by the profile install, listed in $modulesToInstall: remove them from the list.');
  }

  /**
   * Returns the modules enabled by the install of the profile.
   *
   * The "install" list of the profile and the dependencies of its modules,
   * read from the .info.yml files of the profile, of the core and of the
   * modules of the site when they are there.
   *
   * @return string[]
   *   Machine names.
   */
  private function profileInstallModules(string $profile): array {
    $info = [];
    foreach ([$profile, $this->root . '/core/modules', $this->root . '/modules'] as $dir) {
      if (!is_dir($dir)) {
        continue;
      }
      foreach ($this->filesEndingWith($dir, '.info.yml', TRUE) as $path) {
        $info[basename($path, '.info.yml')] ??= $path;
      }
    }

    $profile_info = Yaml::decode(file_get_contents($profile . '/vactory_starter_kit.info.yml'));
    $todo = [...($profile_info['install'] ?? []), ...($profile_info['dependencies'] ?? [])];
    $enabled = [];
    while ($todo) {
      // "project:module (>=1.0)" names the module "module".
      $name = trim(explode('(', array_pop($todo))[0]);
      $name = substr($name, strrpos($name, ':') === FALSE ? 0 : strrpos($name, ':') + 1);
      if (isset($enabled[$name])) {
        continue;
      }
      $enabled[$name] = TRUE;
      if (isset($info[$name])) {
        $data = Yaml::decode(file_get_contents($info[$name])) ?: [];
        $todo = [...$todo, ...($data['dependencies'] ?? [])];
      }
    }
    return array_keys($enabled);
  }

  /**
   * Returns the PHP files of the tests of the profile.
   *
   * @return string[]
   *   Paths of the files.
   */
  private function testFiles(string $profile): array {
    $files = array_filter(
      $this->filesEndingWith($profile . '/modules', '.php', FALSE),
      fn($path) => str_contains($path, '/tests/'),
    );
    sort($files);
    return $files;
  }

  /**
   * Returns the files under a directory whose name ends with a suffix.
   *
   * @param string $dir
   *   The directory.
   * @param string $suffix
   *   The end of the file names.
   * @param bool $skip_tests
   *   Whether to leave out the tests directories.
   *
   * @return string[]
   *   Paths of the files.
   */
  private function filesEndingWith(string $dir, string $suffix, bool $skip_tests): array {
    $skip = $skip_tests ? '@/(node_modules|tests|vendor)/@' : '@/(node_modules|vendor)/@';
    $files = [];
    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
      $path = $file->getPathname();
      if (str_ends_with($path, $suffix) && !preg_match($skip, substr($path, strlen($dir)))) {
        $files[] = $path;
      }
    }
    return $files;
  }

}
