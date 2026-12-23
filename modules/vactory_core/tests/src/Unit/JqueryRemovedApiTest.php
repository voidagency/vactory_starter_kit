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
 * #73174). Minified code calls them on an alias of jQuery: the parameter of
 * a function called with jQuery, as "r.type(o)" in "!function(r){…}(jQuery)"
 * (jQuery Color embedded in unitegallery.js). Known third-party files, not
 * loaded by any library, are listed in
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
      $code = file_get_contents($path);
      $calls = $this->calls($code);
      foreach ($this->aliasCalls($code) as $line => $name) {
        $calls[$line] = isset($calls[$line]) ? $calls[$line] . ', ' . $name : $name;
      }
      ksort($calls);
      foreach ($calls as $line => $name) {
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
   * The search finds the calls on an alias of jQuery, as in minified code.
   */
  public function testSearchedAliasForms(): void {
    $code = implode("\n", [
      '!function(r,n){',
      'var p=r.type(o),q=r.isArray (o);',
      'h(c,function(r){return r.trim()});',
      'o.type(x);r.each(c);r.fn.type(x);',
      '}(jQuery);',
      '(function(e,t){t.trim(s);e.parseJSON(s)})(window,jQuery);',
      '(function(e){e.isFunction(f)})(window);',
      '(function(e){var s=e.trim(" a ")})("text");',
    ]);
    $this->assertSame([
      2 => 'r.type, r.isArray',
      6 => 't.trim',
    ], $this->aliasCalls($code));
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
   * Returns the removed functions called on an alias of jQuery, by line.
   *
   * The alias is the parameter of a function called with jQuery as the
   * argument at its position: "!function(r){…}(jQuery)" or
   * "(function(e,t){…})(window,jQuery)". The calls in a nested function that
   * declares a parameter of the same name are not on jQuery and are skipped.
   * Braces in strings and regular expressions are not told apart: the search
   * is meant for the IIFE of a library, where they are balanced.
   *
   * @return string[]
   *   The names found, keyed by line number.
   */
  private function aliasCalls(string $code): array {
    $functions = $this->functionBodies($code);
    $found = [];
    foreach ($functions as $function) {
      foreach ($this->aliases($code, $function) as $alias) {
        $pattern = '@(?<![\w$.])(' . preg_quote($alias, '@') . '\.(?:' . implode('|', array_keys(self::REMOVED_FUNCTIONS)) . '))(?=\s*\()@';
        preg_match_all($pattern, $code, $matches, PREG_OFFSET_CAPTURE, $function['start']);
        foreach ($matches[1] as [$name, $offset]) {
          if ($offset < $function['end'] && !$this->shadowed($functions, $function, $alias, $offset)) {
            $found[substr_count($code, "\n", 0, $offset) + 1][] = $name;
          }
        }
      }
    }
    ksort($found);
    return array_map(fn ($names) => implode(', ', $names), $found);
  }

  /**
   * Returns the functions of the code: parameters, body start and end.
   *
   * @return array[]
   *   Arrays keyed by "params", "start" (offset of "{") and "end" (offset of
   *   the matching "}"), in the order of their end.
   */
  private function functionBodies(string $code): array {
    preg_match_all('@[{}]@', $code, $braces, PREG_OFFSET_CAPTURE);
    $open = [];
    $functions = [];
    foreach ($braces[0] as [$brace, $offset]) {
      if ($brace === '{') {
        $before = substr($code, max(0, $offset - 300), min(300, $offset));
        $params = preg_match('@\bfunction\b\s*[\w$]*\s*\(([\w$,\s]*)\)\s*$@', $before, $match) ? array_map('trim', explode(',', $match[1])) : NULL;
        $open[] = ['params' => $params, 'start' => $offset];
      }
      elseif ($open) {
        $function = array_pop($open);
        if ($function['params'] !== NULL) {
          $functions[] = $function + ['end' => $offset];
        }
      }
    }
    return $functions;
  }

  /**
   * Returns the parameters of a function that receive jQuery when called.
   *
   * "$" and "jQuery" are left out: calls() already finds them.
   *
   * @return string[]
   *   The aliases.
   */
  private function aliases(string $code, array $function): array {
    $arguments = $this->callArguments($code, $function['end']);
    $aliases = [];
    foreach ($function['params'] as $index => $param) {
      if (in_array($arguments[$index] ?? '', ['jQuery', 'window.jQuery'], TRUE) && !in_array($param, ['$', 'jQuery'], TRUE)) {
        $aliases[] = $param;
      }
    }
    return $aliases;
  }

  /**
   * Returns the arguments of a call right after a function body.
   *
   * @return string[]
   *   The arguments, as written, of "}(…)" or "})(…)"; empty if none.
   */
  private function callArguments(string $code, int $end): array {
    if (!preg_match('@\G\}\s*\)?\s*\(([^()]*)\)@', $code, $match, 0, $end)) {
      return [];
    }
    return array_map('trim', explode(',', $match[1]));
  }

  /**
   * Whether a nested function redeclares the alias around the offset.
   */
  private function shadowed(array $functions, array $outer, string $alias, int $offset): bool {
    foreach ($functions as $function) {
      if ($function['start'] > $outer['start'] && $function['end'] < $outer['end']
        && $function['start'] < $offset && $offset < $function['end']
        && in_array($alias, $function['params'], TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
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
