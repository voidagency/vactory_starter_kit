<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;

/**
 * Every extension of the profile accepts Drupal 10.3 and Drupal 11.
 *
 * Projects keep running Drupal 10 while they move to Drupal 11: an extension
 * that drops one of the two, or still carries the Drupal 8 `core` key, blocks
 * the update of every site that installs the profile.
 *
 * @group vactory_core
 */
class CoreVersionRequirementTest extends UnitTestCase {

  /**
   * Requirement declared by every extension of the profile.
   */
  private const REQUIREMENT = '^10.3 || ^11';

  /**
   * Directories not searched.
   */
  private const SKIPPED_DIRECTORIES = ['.git', 'vendor', 'node_modules'];

  /**
   * Every .info.yml declares the requirement and no Drupal 8 `core` key.
   */
  public function testCoreVersionRequirement(): void {
    $wrong = [];
    $root = dirname(__DIR__, 5);
    foreach ($this->infoFiles($root) as $path) {
      $info = Yaml::decode(file_get_contents($path));
      $relative = substr($path, strlen($root) + 1);
      if (($info['core_version_requirement'] ?? NULL) !== self::REQUIREMENT) {
        $wrong[] = $relative . ': core_version_requirement = ' . var_export($info['core_version_requirement'] ?? NULL, TRUE);
      }
      if (array_key_exists('core', $info)) {
        $wrong[] = $relative . ': Drupal 8 key core';
      }
    }
    $this->assertSame([], $wrong, 'Extensions that do not declare "' . self::REQUIREMENT . '".');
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
