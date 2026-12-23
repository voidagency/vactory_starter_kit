<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * The scripts of the profile do not call functions removed from jQuery 4.
 *
 * Drupal 11 ships jQuery 4, which removed functions deprecated since jQuery
 * 3 ($.parseJSON(), $.isNumeric(), $.trim()…). A call is a TypeError when
 * the script runs, in the browser only: the slider and masonry views of
 * vactory_views and the unitegallery galleries stopped there (Redmine
 * #73174). Known third-party files, not loaded by any library, are listed in
 * tests/fixtures/jquery4-removed-api-known.txt.
 *
 * @group vactory_core
 */
class JqueryRemovedApiTest extends UnitTestCase {

  /**
   * Static functions removed from jQuery 4, with what replaces them.
   */
  private const REMOVED_FUNCTIONS = [
    'camelCase' => 'a local helper',
    'isArray' => 'Array.isArray()',
    'isFunction' => 'typeof value === "function"',
    'isNumeric' => 'a local helper',
    'isWindow' => 'value != null && value === value.window',
    'nodeName' => 'element.nodeName',
    'now' => 'Date.now()',
    'parseJSON' => 'JSON.parse()',
    'trim' => 'String.prototype.trim()',
    'type' => 'typeof, Array.isArray()',
    'unique' => '$.uniqueSort()',
  ];

  /**
   * Properties removed from jQuery 4.
   */
  private const REMOVED_PROPERTIES = ['cssNumber', 'cssProps', 'fx.interval', 'event.global'];

  /**
   * Directories not searched.
   */
  private const SKIPPED_DIRECTORIES = ['.git', 'vendor', 'node_modules'];

  /**
   * No script of the profile calls a function removed from jQuery 4.
   */
  public function testNoRemovedJqueryApi(): void {
    $root = dirname(__DIR__, 5);
    $found = [];
    $files = [];
    foreach ($this->files($root) as $path) {
      $relative = substr($path, strlen($root) + 1);
      foreach ($this->calls(file_get_contents($path)) as $line => $name) {
        $found[] = $relative . ':' . $line . ': ' . $name;
        $files[$relative] = TRUE;
      }
    }
    $known = $this->knownFiles();
    $unknown = array_values(array_filter($found, fn ($case) => !in_array(strstr($case, ':', TRUE), $known, TRUE)));
    $this->assertSame([], $unknown, 'Calls to functions removed from jQuery 4: replace them (' . $this->replacements() . '), or list a third-party file not loaded by any library, with its ticket, in tests/fixtures/jquery4-removed-api-known.txt.');
    $this->assertSame([], array_values(array_diff($known, array_keys($files))), 'Fixed files still listed in tests/fixtures/jquery4-removed-api-known.txt: remove them.');
  }

  /**
   * The search finds the forms used in the scripts, not other objects.
   */
  public function testSearchedForms(): void {
    $code = implode("\n", [
      'var a = $.parseJSON(text);',
      'if (jQuery.isNumeric(x) && jQuery.trim (y)) {}',
      'var b = $.cssNumber;',
      'Array.isArray(c); value.trim(); Date.now(); path.isFunction(); my$.type(d);',
      '// $.isArray(e) in a comment is reported too.',
    ]);
    $this->assertSame([
      1 => '$.parseJSON',
      2 => 'jQuery.isNumeric, jQuery.trim',
      3 => '$.cssNumber',
      5 => '$.isArray',
    ], $this->calls($code));
  }

  /**
   * Returns the removed functions and properties used, by line.
   *
   * @return string[]
   *   The names found, keyed by line number.
   */
  private function calls(string $code): array {
    $functions = implode('|', array_keys(self::REMOVED_FUNCTIONS));
    $properties = implode('|', array_map(fn ($name) => preg_quote($name, '@'), self::REMOVED_PROPERTIES));
    $pattern = '@(?<![\w$.])((?:\$|jQuery)\.(?:(?:' . $functions . ')(?=\s*\()|(?:' . $properties . ')\b))@';
    $found = [];
    foreach (explode("\n", $code) as $index => $line) {
      if (preg_match_all($pattern, $line, $matches)) {
        $found[$index + 1] = implode(', ', $matches[1]);
      }
    }
    return $found;
  }

  /**
   * Returns the replacements, for the failure message.
   */
  private function replacements(): string {
    $replacements = [];
    foreach (self::REMOVED_FUNCTIONS as $name => $replacement) {
      $replacements[] = '$.' . $name . '(): ' . $replacement;
    }
    return implode('; ', $replacements);
  }

  /**
   * Returns the known files, relative to the profile.
   *
   * @return string[]
   *   The files.
   */
  private function knownFiles(): array {
    $known = [];
    foreach (file(dirname(__DIR__, 2) . '/fixtures/jquery4-removed-api-known.txt', FILE_IGNORE_NEW_LINES) as $line) {
      $line = trim($line);
      if ($line !== '' && !str_starts_with($line, '#')) {
        $known[] = trim(explode('|', $line)[0]);
      }
    }
    return $known;
  }

  /**
   * Lists the scripts under the given directory.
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
