<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\Tests\vactory_core\Traits\RequiresRepositoryFilesTrait;

/**
 * Tests of the profile skip the files left out of the Composer package.
 *
 * The archive that Composer installs leaves out the export-ignore paths of
 * .gitattributes (scripts/stack, scripts/ci...). A project that runs the tests
 * of the profile saw the tests reading them fail (Redmine #73256). Every
 * string of a test file of the profile that names such a path must be the
 * argument of requireRepositoryPath() (RequiresRepositoryFilesTrait), which
 * skips the test in the package. Comments and skip messages are not read.
 *
 * Static check: it runs in the package too, without git nor a second PHPUnit.
 * A path built from pieces ('scripts' . '/stack') is not seen.
 *
 * @group vactory_core
 */
class RepositoryFilesInTestsTest extends UnitTestCase {

  use RequiresRepositoryFilesTrait;

  /**
   * Calls whose first argument may name an export-ignore path.
   *
   * The trait, and the message of a skipped test, which reads nothing.
   */
  private const ALLOWED_CALLS = ['requireRepositoryPath', 'markTestSkipped', 'markTestIncomplete'];

  /**
   * No test file reads an export-ignore path outside requireRepositoryPath().
   */
  public function testExportIgnoredPathsReadThroughTrait(): void {
    $root = self::profileRoot();
    $ignored = self::exportIgnoredPaths($root);
    $this->assertNotEmpty($ignored, 'No export-ignore path read from .gitattributes.');
    $files = new \RegexIterator(
      new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/modules', \FilesystemIterator::SKIP_DOTS)),
      '@/tests/.+\.php$@'
    );
    $found = [];
    foreach ($files as $file) {
      $path = substr($file->getPathname(), strlen($root) + 1);
      if (preg_match('@/(node_modules|vendor)/@', $path)) {
        continue;
      }
      foreach ($this->unguardedReads(file_get_contents($file->getPathname()), $ignored) as $line => $string) {
        $found[] = "$path:$line $string";
      }
    }
    sort($found);
    $this->assertSame([], $found, 'Test files reading a path absent from the Composer package (export-ignore in .gitattributes) without skipping: pass the path, relative to the profile, to $this->requireRepositoryPath() of RequiresRepositoryFilesTrait.');
  }

  /**
   * The check sees a direct read, not the trait, a comment or a skip message.
   */
  public function testCheckFindsUnguardedRead(): void {
    $ignored = self::exportIgnoredPaths(self::profileRoot());
    $path = $ignored[0] . '/file';
    $code = "<?php\n"
      . "// Reads $path.\n"
      . "\$a = \$this->requireRepositoryPath('$path');\n"
      . "\$b = __DIR__ . '/../../../../../$path';\n"
      . "\$c = \"\$dir/$path\";\n"
      . "\$d = '{$ignored[0]}x/file';\n"
      . "\$this->markTestSkipped('No tool, see $path.');\n";
    $this->assertSame([
      4 => "'/../../../../../$path'",
      5 => "/$path",
    ], $this->unguardedReads($code, $ignored));
  }

  /**
   * Returns the strings naming an export-ignore path outside the trait.
   *
   * @param string $code
   *   PHP code.
   * @param string[] $ignored
   *   Export-ignore paths.
   *
   * @return string[]
   *   Strings, by line.
   */
  private function unguardedReads(string $code, array $ignored): array {
    $pattern = '@(^|[^\w.-])(' . implode('|', array_map(fn($p) => preg_quote($p, '@'), $ignored)) . ')($|[^\w.-])@';
    $skipped = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
    $tokens = array_values(array_filter(token_get_all($code), fn($t) => !is_array($t) || !in_array($t[0], $skipped, TRUE)));
    $found = [];
    foreach ($tokens as $i => $token) {
      if (!is_array($token) || !in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], TRUE) || !preg_match($pattern, $token[1])) {
        continue;
      }
      $call = $i >= 2 && $tokens[$i - 1] === '(' && is_array($tokens[$i - 2]) && in_array($tokens[$i - 2][1], self::ALLOWED_CALLS, TRUE);
      if (!$call) {
        $found[$token[2]] = $token[1];
      }
    }
    return $found;
  }

}
