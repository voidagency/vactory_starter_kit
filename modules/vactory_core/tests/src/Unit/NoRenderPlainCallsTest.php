<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * The profile does not call RendererInterface::renderPlain().
 *
 * The method is deprecated since Drupal 10.3 and removed in Drupal 12;
 * renderInIsolation() is the replacement, with the same behaviour (Redmine
 * #72240). A call left behind breaks the site only on the Drupal 12 upgrade.
 *
 * @group vactory_core
 */
class NoRenderPlainCallsTest extends UnitTestCase {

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
   * No file of the profile outside its tests calls renderPlain(.
   *
   * The tests are out of the search: RenderInIsolationOutputTest calls the
   * deprecated method on purpose, to compare it with its replacement.
   */
  public function testNoRenderPlainCall(): void {
    $found = [];
    $root = dirname(__DIR__, 5);
    foreach ($this->files($root) as $path) {
      if ($path === __FILE__) {
        continue;
      }
      $relative = substr($path, strlen($root) + 1);
      if (str_starts_with($relative, 'tests/') || str_contains($relative, '/tests/')) {
        continue;
      }
      if (preg_match_all('/\brenderPlain\s*\(/', file_get_contents($path), $matches)) {
        $found[] = $relative . ': ' . count($matches[0]) . ' call(s) (use renderInIsolation())';
      }
    }
    $this->assertSame([], $found, 'RendererInterface::renderPlain() is deprecated since Drupal 10.3 and removed in Drupal 12; use renderInIsolation().');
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
