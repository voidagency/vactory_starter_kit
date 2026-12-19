<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The profile's JavaScript does not use CKEditor 4.
 *
 * CKEditor 4 left the core in Drupal 10: its global CKEDITOR is never
 * defined, so code written for it never runs. Such code was still attached
 * on every admin page and in the dynamic field modal (Redmine #72975).
 *
 * @group vactory_core
 */
class NoCkeditor4CodeTest extends UnitTestCase {

  /**
   * Directories not searched.
   */
  private const SKIPPED_DIRECTORIES = ['.git', 'vendor', 'node_modules'];

  /**
   * No JavaScript file of the profile refers to the CKEDITOR global.
   */
  public function testNoCkeditor4Global(): void {
    $found = [];
    $root = dirname(__DIR__, 5);
    foreach ($this->files($root) as $path) {
      foreach (file($path) as $number => $line) {
        if (preg_match('/\bCKEDITOR\b/', $line)) {
          $found[] = substr($path, strlen($root) + 1) . ':' . ($number + 1);
        }
      }
    }
    $this->assertSame([], $found, 'JavaScript written for CKEditor 4, which Drupal 10+ does not load (use the CKEditor 5 API).');
  }

  /**
   * The vactory_core/ckeditor_config library stays declared until 3.5.0.
   *
   * A project may attach or extend it: it is kept, deprecated, without
   * script. Drupal refuses a library without asset nor dependency, and then
   * every library of vactory_core ("Incomplete library definition").
   */
  public function testCkeditorConfigLibraryDeprecated(): void {
    $libraries = Yaml::parseFile(dirname(__DIR__, 3) . '/vactory_core.libraries.yml');
    $library = $libraries['ckeditor_config'];
    $this->assertStringContainsString('is removed from vactory_starter_kit:3.5.0', $library['deprecated']);
    $this->assertArrayNotHasKey('js', $library);
    $this->assertNotEmpty($library['dependencies']);
  }

  /**
   * Lists the JavaScript files under the given directory.
   */
  private function files(string $root): \Generator {
    $directory = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS);
    $filter = new \RecursiveCallbackFilterIterator($directory, function (\SplFileInfo $file): bool {
      if ($file->isDir()) {
        return !in_array($file->getFilename(), self::SKIPPED_DIRECTORIES, TRUE);
      }
      return $file->getExtension() === 'js';
    });
    foreach (new \RecursiveIteratorIterator($filter) as $file) {
      yield $file->getPathname();
    }
  }

}
