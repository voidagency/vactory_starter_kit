<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * The code of the profile does not depend on a placeholder image service.
 *
 * The dummy pages of the dynamic field downloaded their images from
 * picsum.photos: without network access the generation failed, and the CI
 * with it (Redmine #72981). An image of dummy content is shipped by the
 * profile.
 *
 * @group vactory_core
 */
class NoPlaceholderImageServiceTest extends UnitTestCase {

  /**
   * Hosts of placeholder image services.
   */
  private const PATTERN = '~\b(picsum\.photos|(via\.)?placeholder\.com|placehold\.(it|co)|source\.unsplash\.com|unsplash\.it|loremflickr\.com|dummyimage\.com|lorempixel\.com|fakeimg\.pl|placekitten\.com)\b~i';

  /**
   * Extensions of the files searched: PHP and JavaScript.
   */
  private const EXTENSIONS = [
    'php', 'module', 'install', 'inc', 'theme', 'profile', 'js', 'mjs', 'ts', 'tsx', 'jsx',
  ];

  /**
   * Directories not searched: tests may name these hosts.
   */
  private const SKIPPED_DIRECTORIES = ['.git', 'vendor', 'node_modules', 'tests'];

  /**
   * No PHP or JavaScript file of the profile names a placeholder image host.
   */
  public function testNoPlaceholderImageService(): void {
    $found = [];
    $root = dirname(__DIR__, 5);
    foreach ($this->files($root) as $path) {
      if (preg_match_all(self::PATTERN, file_get_contents($path), $matches)) {
        $found[] = substr($path, strlen($root) + 1) . ': ' . implode(', ', array_unique($matches[0]));
      }
    }
    $this->assertSame([], $found, 'Ship the image in the profile instead of loading it from a placeholder service.');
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
