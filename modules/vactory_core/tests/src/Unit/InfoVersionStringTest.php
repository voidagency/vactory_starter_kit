<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;

/**
 * The version of every extension of the profile is a string.
 *
 * "version: 1.0" without quotes is a YAML number: deprecated since Drupal
 * 11.4, an error announced for Drupal 13 (Redmine #73036). The key is read
 * by the extension list of every site that installs the profile.
 *
 * @group vactory_core
 */
class InfoVersionStringTest extends UnitTestCase {

  /**
   * Directories not searched.
   */
  private const SKIPPED_DIRECTORIES = ['.git', 'vendor', 'node_modules'];

  /**
   * Every .info.yml that has a version gives it as a string.
   */
  public function testVersionIsString(): void {
    $wrong = [];
    $root = dirname(__DIR__, 5);
    foreach ($this->infoFiles($root) as $path) {
      $info = Yaml::decode(file_get_contents($path)) ?: [];
      if (array_key_exists('version', $info) && !is_string($info['version'])) {
        $wrong[] = substr($path, strlen($root) + 1) . ': version = ' . var_export($info['version'], TRUE);
      }
    }
    $this->assertSame([], $wrong, 'Extensions whose version is not a string.');
  }

  /**
   * Lists the .info.yml files under the given directory.
   */
  private function infoFiles(string $root): \Generator {
    $directories = new \RecursiveCallbackFilterIterator(
      new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
      static fn(\SplFileInfo $file): bool => !$file->isDir() || !in_array($file->getFilename(), self::SKIPPED_DIRECTORIES, TRUE),
    );
    foreach (new \RecursiveIteratorIterator($directories) as $file) {
      if ($file->isFile() && str_ends_with($file->getFilename(), '.info.yml')) {
        yield $file->getPathname();
      }
    }
  }

}
