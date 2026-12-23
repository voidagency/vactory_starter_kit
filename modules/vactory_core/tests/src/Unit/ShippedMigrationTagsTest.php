<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;

/**
 * Migrations shipped by the profile give migration_tags as a list.
 *
 * The schema of migrate_plus.migration.* types migration_tags as a sequence;
 * a NULL value fails the strict schema check when a module is installed.
 * Until 3.4.1 (Redmine #73166), three migrations of vactory_locator shipped
 * "migration_tags: null".
 *
 * @group vactory_core
 */
class ShippedMigrationTagsTest extends UnitTestCase {

  /**
   * Directories not searched.
   */
  private const SKIPPED_DIRECTORIES = ['.git', 'vendor', 'node_modules'];

  /**
   * Every shipped migration has no migration_tags, or a list.
   */
  public function testMigrationTagsAreLists(): void {
    $root = dirname(__DIR__, 5);
    $checked = 0;
    $found = [];
    foreach ($this->migrations($root) as $path) {
      $migration = Yaml::decode(file_get_contents($path));
      $checked++;
      if (is_array($migration) && array_key_exists('migration_tags', $migration) && !is_array($migration['migration_tags'])) {
        $found[] = substr($path, strlen($root) + 1) . ': ' . var_export($migration['migration_tags'], TRUE);
      }
    }
    $this->assertGreaterThan(0, $checked);
    $this->assertSame([], $found, 'Shipped migrations give migration_tags as something else than a list.');
  }

  /**
   * Lists the shipped migrate_plus migrations under the given directory.
   */
  private function migrations(string $root): \Generator {
    $directory = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS);
    $filter = new \RecursiveCallbackFilterIterator($directory, function (\SplFileInfo $file): bool {
      if ($file->isDir()) {
        return !in_array($file->getFilename(), self::SKIPPED_DIRECTORIES, TRUE);
      }
      return str_starts_with($file->getFilename(), 'migrate_plus.migration.') && $file->getExtension() === 'yml';
    });
    foreach (new \RecursiveIteratorIterator($filter) as $file) {
      yield $file->getPathname();
    }
  }

}
