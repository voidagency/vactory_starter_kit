<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * Modules of the profile do not ship the config of another extension.
 *
 * Since Drupal 11.1 the module installer installs several modules per call.
 * A module that ships, in config/install, a config that another extension
 * also ships (its settings, for example) fails with PreExistingConfigException
 * when both are installed in the same call (Redmine #72201). Set the values
 * in hook_install() instead. The config/install of the profile itself is not
 * checked: the config of the profile replaces that of the modules.
 *
 * Known cases are listed, each with its ticket, in
 * tests/fixtures/module-config-of-other-extensions.txt.
 *
 * @group vactory_core
 */
class ModuleConfigOfOtherExtensionsTest extends UnitTestCase {

  /**
   * No module config/install file is shipped by another extension too.
   */
  public function testNoConfigOfOtherExtensions(): void {
    $profile = dirname(__DIR__, 5);
    $shipped_elsewhere = [];
    foreach ([$this->root . '/core/modules', $this->root . '/modules'] as $dir) {
      $shipped_elsewhere += array_fill_keys(array_keys($this->installFiles($dir)), TRUE);
    }
    $profile_files = $this->installFiles($profile . '/modules');
    $this->assertNotEmpty($profile_files);

    $found = [];
    foreach ($profile_files as $name => $paths) {
      if (isset($shipped_elsewhere[$name]) || count($paths) > 1) {
        foreach ($paths as $path) {
          $found[] = substr($path, strlen($profile) + 1);
        }
      }
    }
    sort($found);
    $known = $this->knownCases();
    $this->assertSame([], array_values(array_diff($found, $known)), 'Module config/install files also shipped by another extension: set the values in hook_install(), or list the file with its ticket in tests/fixtures/module-config-of-other-extensions.txt.');
    $this->assertSame([], array_values(array_diff($known, $found)), 'Fixed cases still listed in tests/fixtures/module-config-of-other-extensions.txt: remove them.');
  }

  /**
   * Returns the config/install files under a directory, by file name.
   *
   * @return string[][]
   *   Paths, keyed by file name.
   */
  private function installFiles(string $dir): array {
    $files = [];
    if (!is_dir($dir)) {
      return $files;
    }
    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
      $path = $file->getPathname();
      if (preg_match('@/config/install/[^/]+\.yml$@', $path) && !preg_match('@/(tests|node_modules|vendor)/@', $path)) {
        $files[$file->getFilename()][] = $path;
      }
    }
    return $files;
  }

  /**
   * Returns the known cases, as paths relative to the profile.
   *
   * @return string[]
   *   Paths of the files.
   */
  private function knownCases(): array {
    $lines = file(dirname(__DIR__, 2) . '/fixtures/module-config-of-other-extensions.txt', FILE_IGNORE_NEW_LINES);
    $known = [];
    foreach ($lines as $line) {
      $line = trim($line);
      if ($line !== '' && !str_starts_with($line, '#')) {
        $known[] = trim(explode('|', $line)[0]);
      }
    }
    sort($known);
    return $known;
  }

}
