<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * The profile does not use classes removed from the core it supports.
 *
 * A type declared on a removed class breaks only when the code runs (fatal
 * error or TypeError), often far from the tests: the services typed on
 * ContainerAwareEventDispatcher, removed in Drupal 11.4, made every node
 * form answer 500 on a site with vactory_notifications (Redmine #72350).
 *
 * @group vactory_core
 */
class RemovedCoreClassesTest extends UnitTestCase {

  /**
   * Classes removed from the core, with the class to use instead.
   */
  private const REMOVED = [
    'Drupal\Component\EventDispatcher\ContainerAwareEventDispatcher' => 'Symfony\Contracts\EventDispatcher\EventDispatcherInterface',
  ];

  /**
   * Extensions of the files searched.
   */
  private const EXTENSIONS = [
    'php', 'module', 'install', 'inc', 'theme', 'profile', 'yml',
  ];

  /**
   * Directories not searched.
   */
  private const SKIPPED_DIRECTORIES = ['.git', 'vendor', 'node_modules'];

  /**
   * No file of the profile refers to a removed core class.
   */
  public function testNoRemovedCoreClass(): void {
    $found = [];
    $root = dirname(__DIR__, 5);
    foreach ($this->files($root) as $path) {
      if ($path === __FILE__) {
        continue;
      }
      $contents = file_get_contents($path);
      foreach (self::REMOVED as $class => $replacement) {
        if (str_contains($contents, $class)) {
          $found[] = substr($path, strlen($root) + 1) . ': ' . $class . ' (use ' . $replacement . ')';
        }
      }
    }
    $this->assertSame([], $found, 'Classes removed from the core are still used.');
  }

  /**
   * No FileSystemInterface::EXISTS_* constant: FileExists instead.
   *
   * Deprecated in Drupal 10.3, removed in Drupal 12; FileExists exists since
   * Drupal 10.3, the oldest core of the profile (Redmine #73059).
   */
  public function testNoFileSystemExistsConstant(): void {
    $found = [];
    $root = dirname(__DIR__, 5);
    foreach ($this->files($root) as $path) {
      if ($path === __FILE__) {
        continue;
      }
      if (preg_match_all('/\bFileSystem(?:Interface)?::EXISTS_(?:REPLACE|RENAME|ERROR)\b/', file_get_contents($path), $matches)) {
        $found[] = substr($path, strlen($root) + 1) . ': ' . implode(', ', array_unique($matches[0])) . ' (use \\Drupal\\Core\\File\\FileExists)';
      }
    }
    $this->assertSame([], $found, 'Constants removed from the core in Drupal 12 are still used.');
  }

  /**
   * Lists the files searched under the given directory.
   */
  private function files(string $root): \Generator {
    $directory = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS);
    $filter = new \RecursiveCallbackFilterIterator($directory, function (\SplFileInfo $file): bool {
      if ($file->isDir()) {
        return !in_array($file->getFilename(), self::SKIPPED_DIRECTORIES, TRUE);
      }
      return in_array($file->getExtension(), self::EXTENSIONS, TRUE);
    });
    foreach (new \RecursiveIteratorIterator($filter) as $file) {
      yield $file->getPathname();
    }
  }

}
