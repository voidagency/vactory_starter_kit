<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * No PHP file of the profile raises a deprecation when it is compiled.
 *
 * Such a deprecation (an optional parameter before a required one, for
 * instance) is written on every request that loads the file, and becomes an
 * error in a later PHP version. Until 3.4.1 (Redmine #73166),
 * MenuBasedBreadcrumbBuilder::getPathLinks() declared an optional $path before
 * the required $langcode.
 *
 * Each file is checked with "php -l", which compiles it without running it.
 *
 * @group vactory_core
 */
class CompileTimeDeprecationsTest extends UnitTestCase {

  /**
   * Extensions of the files checked.
   */
  private const EXTENSIONS = [
    'php', 'module', 'install', 'inc', 'theme', 'profile', 'engine',
  ];

  /**
   * Directories not checked.
   */
  private const SKIPPED_DIRECTORIES = ['.git', 'vendor', 'node_modules'];

  /**
   * Files given to one "php -l" (PHP 8.3 and later lint several files).
   */
  private const BATCH = 100;

  /**
   * No file of the profile raises a deprecation at compile time.
   */
  public function testNoCompileTimeDeprecation(): void {
    $root = dirname(__DIR__, 5);
    $files = iterator_to_array($this->files($root), FALSE);
    $this->assertNotEmpty($files);
    $batch = PHP_VERSION_ID >= 80300 ? self::BATCH : 1;
    $found = [];
    foreach (array_chunk($files, $batch) as $chunk) {
      foreach ($this->lint($chunk) as $line) {
        if (str_contains($line, 'Deprecated:')) {
          $found[] = str_replace($root . '/', '', trim($line));
        }
      }
    }
    $this->assertSame([], $found, 'PHP files of the profile raise deprecations when compiled.');
  }

  /**
   * Lints the given files and returns the output lines.
   */
  private function lint(array $files): array {
    $command = array_merge([
      PHP_BINARY, '-n',
      '-d', 'error_reporting=-1',
      '-d', 'display_errors=stdout',
      '-d', 'log_errors=0',
      '-l',
    ], $files);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $this->assertIsResource($process);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    return explode("\n", $output);
  }

  /**
   * Lists the files checked under the given directory.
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
