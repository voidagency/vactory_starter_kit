<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;

/**
 * No module is listed twice in an install or dependency list of the profile.
 *
 * A duplicate has no effect on the installation, but it hides the real list:
 * removing the module later leaves the second line, and a reviewer reads a
 * list that is not the one Drupal uses (Redmine #73057).
 *
 * @group vactory_core
 */
class InfoDuplicateEntriesTest extends UnitTestCase {

  /**
   * Keys of an .info.yml that list extensions.
   */
  private const LIST_KEYS = ['install', 'dependencies', 'test_dependencies', 'themes'];

  /**
   * Directories not searched.
   */
  private const SKIPPED_DIRECTORIES = ['.git', 'vendor', 'node_modules'];

  /**
   * Every list of every .info.yml names each extension once.
   */
  public function testNoDuplicateEntries(): void {
    $duplicates = [];
    $root = dirname(__DIR__, 5);
    foreach ($this->infoFiles($root) as $path) {
      $info = Yaml::decode(file_get_contents($path));
      $relative = substr($path, strlen($root) + 1);
      foreach (self::LIST_KEYS as $key) {
        if (!is_array($info[$key] ?? NULL)) {
          continue;
        }
        $counts = array_count_values(array_filter($info[$key], 'is_string'));
        foreach (array_keys(array_filter($counts, static fn(int $count): bool => $count > 1)) as $name) {
          $duplicates[] = $relative . ': ' . $key . ': ' . $name;
        }
      }
    }
    $this->assertSame([], $duplicates, 'Extensions listed more than once.');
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
