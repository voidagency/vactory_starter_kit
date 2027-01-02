<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * CSV calls of the profile pass the escape character explicitly.
 *
 * Since PHP 8.4, fgetcsv(), fputcsv() and str_getcsv() raise a deprecation
 * when $escape is not passed (Redmine #73244). The profile reads and writes
 * CSV files with the backslash as escape character, the current default:
 * every call must name it, so reading and writing stay aligned and no
 * deprecation is raised.
 *
 * @group vactory_core
 */
class CsvEscapeArgumentTest extends UnitTestCase {

  /**
   * Extensions of the files searched.
   */
  private const EXTENSIONS = ['php', 'module', 'install', 'inc', 'theme', 'profile'];

  /**
   * Directories not searched.
   */
  private const SKIPPED_DIRECTORIES = ['.git', 'vendor', 'node_modules', 'tests'];

  /**
   * The CSV functions and the number of arguments up to $escape.
   *
   * Each takes $escape as its fifth argument (fgetcsv(), fputcsv()) or
   * fourth (str_getcsv()).
   */
  private const CSV_FUNCTIONS = [
    'fgetcsv' => 5,
    'fputcsv' => 5,
    'str_getcsv' => 4,
  ];

  /**
   * The escape character as a PHP string literal: a single backslash.
   */
  private const ESCAPE_LITERALS = ["'\\\\'", "\"\\\\\""];

  /**
   * No CSV call of the profile omits $escape or gives it another value.
   */
  public function testCsvCallsPassEscape(): void {
    $found = [];
    $root = dirname(__DIR__, 5);
    foreach ($this->files($root) as $path) {
      foreach (self::findOffenders(file_get_contents($path)) as $offense) {
        $found[] = substr($path, strlen($root) + 1) . ': ' . $offense;
      }
    }
    $this->assertSame([], $found, 'CSV calls without $escape or with another escape: pass the escape character explicitly, "\\" as elsewhere in the profile.');
  }

  /**
   * The guard flags a CSV call without $escape, or with another escape.
   *
   * The detection is played on a fixture, so a guard that would flag
   * nothing fails here instead of passing on an empty repository.
   */
  public function testGuardDetectsCallsWithoutEscape(): void {
    $code = "<?php\n"
      . "fgetcsv(\$handle);\n"
      . "fgetcsv(\$handle, 0, ';');\n"
      . "fputcsv(\$fp, \$row, ';');\n"
      . "str_getcsv(\$line);\n"
      . "fgetcsv(\$handle, NULL, ',', '\"', ';');\n"
      . "fgetcsv(\$handle, NULL, ',', '\"', \$escape);\n";
    $offenses = self::findOffenders($code);
    $this->assertCount(6, $offenses);
    $this->assertStringContainsString('fgetcsv() at line 2 without $escape', $offenses[0]);
    $this->assertStringContainsString('fgetcsv() at line 3 without $escape', $offenses[1]);
    $this->assertStringContainsString('fputcsv() at line 4 without $escape', $offenses[2]);
    $this->assertStringContainsString('str_getcsv() at line 5 without $escape', $offenses[3]);
    $this->assertStringContainsString('fgetcsv() at line 6 with another escape', $offenses[4]);
    $this->assertStringContainsString('fgetcsv() at line 7 with another escape', $offenses[5]);

    $correct = "<?php\n"
      . "fgetcsv(\$handle, NULL, ';', '\"', '\\\\');\n"
      . "fputcsv(\$fp, \$row, ';', '\"', '\\\\');\n"
      . "str_getcsv(\$line, ';', '\"', '\\\\');\n";
    $this->assertSame([], self::findOffenders($correct), 'A call passing the backslash escape is not flagged.');
  }

  /**
   * The guard flags a fully qualified CSV call without $escape.
   *
   * \fgetcsv() and friends are tokenized T_NAME_FULLY_QUALIFIED since PHP 8;
   * they are calls of the global function and must be flagged too.
   */
  public function testFullyQualifiedCallsAreFlagged(): void {
    $code = "<?php\n"
      . "\\fgetcsv(\$handle);\n"
      . "\\fputcsv(\$fp, \$row);\n"
      . "\\str_getcsv(\$line);\n";
    $this->assertCount(3, self::findOffenders($code), 'Fully qualified CSV calls without $escape are flagged by the guard.');

    $correct = "<?php\n"
      . "\\fgetcsv(\$handle, NULL, ';', '\"', '\\\\');\n"
      . "\\fputcsv(\$fp, \$row, ';', '\"', '\\\\');\n"
      . "\\str_getcsv(\$line, ';', '\"', '\\\\');\n";
    $this->assertSame([], self::findOffenders($correct), 'A fully qualified call passing the backslash escape is not flagged.');
  }

  /**
   * Lists the CSV calls of the given code that do not pass $escape.
   *
   * @return string[]
   *   One message per offending call, with its function and line.
   */
  public static function findOffenders(string $code): array {
    $offenses = [];
    if (!str_contains($code, '<?php')) {
      // An excerpt of a method, without the opening tag: token_get_all()
      // would read it as inline HTML and find no call.
      $code = "<?php\n" . $code;
    }
    $tokens = token_get_all($code);
    foreach ($tokens as $index => $token) {
      if (!is_array($token)) {
        continue;
      }
      $name = self::csvFunctionName($token);
      if ($name === NULL) {
        continue;
      }
      $call = self::inspectCall($tokens, $index, $name);
      if ($call === NULL) {
        continue;
      }
      if ($call['count'] < self::CSV_FUNCTIONS[$name]) {
        $offenses[] = $name . '() at line ' . $token[2] . ' without $escape';
      }
      elseif (!in_array($call['escape'], self::ESCAPE_LITERALS, TRUE)) {
        $offenses[] = $name . '() at line ' . $token[2] . ' with another escape';
      }
    }
    return $offenses;
  }

  /**
   * The CSV function a token names, or NULL when it names no CSV function.
   *
   * A call written with a leading backslash, \fgetcsv(), is tokenized
   * T_NAME_FULLY_QUALIFIED since PHP 8, not T_STRING; it is still a call of
   * the global function and still raises the PHP 8.4 deprecation.
   */
  private static function csvFunctionName(array $token): ?string {
    if ($token[0] === T_STRING) {
      $name = $token[1];
    }
    elseif ($token[0] === T_NAME_FULLY_QUALIFIED) {
      $name = ltrim($token[1], '\\');
    }
    else {
      return NULL;
    }
    return isset(self::CSV_FUNCTIONS[$name]) ? $name : NULL;
  }

  /**
   * Reads the arguments of the call whose name token is at $index.
   *
   * @return array|null
   *   The number of arguments and the $escape literal, or NULL when the
   *   name is not a call.
   */
  private static function inspectCall(array $tokens, int $index, string $name): ?array {
    $count = count($tokens);
    $i = $index + 1;
    $skipped = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
    while (isset($tokens[$i]) && is_array($tokens[$i]) && in_array($tokens[$i][0], $skipped, TRUE)) {
      $i++;
    }
    if (!isset($tokens[$i]) || $tokens[$i] !== '(') {
      return NULL;
    }
    $depth = 0;
    $argIndex = 0;
    $seen = FALSE;
    $escape = NULL;
    $escapeIndex = self::CSV_FUNCTIONS[$name] - 1;
    for (; $i < $count; $i++) {
      $token = $tokens[$i];
      if ($token === '(' || $token === '[' || $token === '{') {
        $depth++;
        continue;
      }
      if ($token === ')' || $token === ']' || $token === '}') {
        $depth--;
        if ($depth === 0) {
          return ['count' => $seen ? $argIndex + 1 : 0, 'escape' => $escape];
        }
        continue;
      }
      if ($depth === 1 && $token === ',') {
        $argIndex++;
        $seen = TRUE;
        continue;
      }
      if ($depth >= 1) {
        $seen = TRUE;
        if ($depth === 1 && $argIndex === $escapeIndex && $escape === NULL
          && is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
          $escape = $token[1];
        }
      }
    }
    return NULL;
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
