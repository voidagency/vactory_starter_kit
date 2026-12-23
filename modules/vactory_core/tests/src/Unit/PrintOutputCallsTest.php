<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * Debug functions that return a string are called with their return flag.
 *
 * Without it, print_r() and var_export() write to the output (the HTTP
 * response, or the output of a cron or Drush command) instead of returning
 * the string. Until 3.4.1 (Redmine #73163), vactory_webform_auto_export
 * passed print_r($output) to a log message.
 *
 * @group vactory_core
 */
class PrintOutputCallsTest extends UnitTestCase {

  /**
   * Functions that print unless their second argument is TRUE.
   */
  private const FUNCTIONS = ['print_r', 'var_export'];

  /**
   * Extensions of the files searched.
   */
  private const EXTENSIONS = ['php', 'module', 'install', 'inc', 'theme', 'profile'];

  /**
   * Directories not searched.
   */
  private const SKIPPED_DIRECTORIES = ['.git', 'vendor', 'node_modules'];

  /**
   * No file of the profile calls them with a single argument.
   */
  public function testReturnFlagIsGiven(): void {
    $root = dirname(__DIR__, 5);
    $found = [];
    foreach ($this->files($root) as $path) {
      foreach ($this->singleArgumentCalls(file_get_contents($path)) as $line => $function) {
        $found[] = substr($path, strlen($root) + 1) . ':' . $line . ': ' . $function . '()';
      }
    }
    $this->assertSame([], $found, 'print_r() or var_export() writes to the output: pass TRUE as second argument.');
  }

  /**
   * Returns the calls of FUNCTIONS with one argument, keyed by line.
   */
  private function singleArgumentCalls(string $code): array {
    $calls = [];
    $tokens = token_get_all($code);
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
      $token = $tokens[$i];
      $names = [T_STRING, T_NAME_FULLY_QUALIFIED];
      if (!is_array($token) || !in_array($token[0], $names, TRUE) || !in_array(strtolower(ltrim($token[1], '\\')), self::FUNCTIONS, TRUE)) {
        continue;
      }
      $previous = $this->significant($tokens, $i, -1);
      $not_calls = [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NULLSAFE_OBJECT_OPERATOR];
      if ($previous !== NULL && is_array($tokens[$previous]) && in_array($tokens[$previous][0], $not_calls, TRUE)) {
        continue;
      }
      $next = $this->significant($tokens, $i, 1);
      if ($next === NULL || $tokens[$next] !== '(') {
        continue;
      }
      if ($this->argumentCount($tokens, $next) === 1) {
        $calls[$token[2]] = $token[1];
      }
    }
    return $calls;
  }

  /**
   * Returns the index of the next significant token in a direction.
   */
  private function significant(array $tokens, int $index, int $step): ?int {
    for ($j = $index + $step; isset($tokens[$j]); $j += $step) {
      if (!is_array($tokens[$j]) || !in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], TRUE)) {
        return $j;
      }
    }
    return NULL;
  }

  /**
   * Counts the top-level arguments of the call opened at the given index.
   */
  private function argumentCount(array $tokens, int $open): int {
    $depth = 0;
    $arguments = 1;
    $empty = TRUE;
    for ($j = $open; isset($tokens[$j]); $j++) {
      $text = is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
      $opens = is_array($tokens[$j]) && in_array($tokens[$j][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], TRUE);
      if ($opens || in_array($text, ['(', '[', '{'], TRUE)) {
        $depth++;
        continue;
      }
      if (in_array($text, [')', ']', '}'], TRUE)) {
        $depth--;
        if ($depth === 0) {
          return $empty ? 0 : $arguments;
        }
        continue;
      }
      if ($depth === 1 && $text === ',') {
        $arguments++;
        continue;
      }
      if (!is_array($tokens[$j]) || $tokens[$j][0] !== T_WHITESPACE) {
        $empty = FALSE;
      }
    }
    return $arguments;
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
