<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * Every test file of the profile is in a directory that the CI runs.
 *
 * The CI (phpunit.xml of the vactory-ci image) runs the test suites from
 * fixed directories of the modules, and of their submodules:
 * tests/src/Unit, tests/src/Kernel, tests/src/ExistingSite,
 * tests/src/ExistingSiteJavascript, and tests/Functional (existing site
 * tests with a browser). A *Test.php file anywhere else, tests/src/Functional
 * or the tests/ directory of the profile itself for example, is never run:
 * it can fail unseen (Redmine #72278).
 *
 * Known cases are listed, each with its ticket, in
 * tests/fixtures/test-files-outside-ci-suites.txt.
 *
 * @group vactory_core
 */
class TestFilesInCiSuitesTest extends UnitTestCase {

  /**
   * Directories of the CI test suites, relative to the profile.
   */
  private const CI_SUITES = '@^modules/[^/]+/(modules/[^/]+/)?tests/(src/(Unit|Kernel|ExistingSite|ExistingSiteJavascript)|Functional)/@';

  /**
   * No *Test.php file of the profile is outside the CI test suites.
   */
  public function testTestFilesAreInCiSuites(): void {
    $found = $this->testFilesOutsideCiSuites(dirname(__DIR__, 5));
    $known = $this->knownCases();
    $this->assertSame([], array_values(array_diff($found, $known)), 'Test files the CI never runs: move them to tests/src/Unit, tests/src/Kernel, tests/src/ExistingSite, tests/src/ExistingSiteJavascript or tests/Functional of a module, or list them with their ticket in tests/fixtures/test-files-outside-ci-suites.txt.');
    $this->assertSame([], array_values(array_diff($known, $found)), 'Fixed cases still listed in tests/fixtures/test-files-outside-ci-suites.txt: remove them.');
  }

  /**
   * A profile installed by Composer has no tests/ directory at its root.
   *
   * The archive leaves out tests/e2e (.gitattributes), the only content of
   * that directory (Redmine #72343).
   */
  public function testProfileWithoutTestsDirectory(): void {
    $profile = sys_get_temp_dir() . '/vsk-72343-' . bin2hex(random_bytes(4));
    mkdir($profile . '/modules/foo/tests/src/Unit', 0777, TRUE);
    mkdir($profile . '/modules/foo/tests/src/Functional', 0777, TRUE);
    touch($profile . '/modules/foo/tests/src/Unit/InSuiteTest.php');
    touch($profile . '/modules/foo/tests/src/Functional/OutsideTest.php');
    try {
      $this->assertSame(['modules/foo/tests/src/Functional/OutsideTest.php'], $this->testFilesOutsideCiSuites($profile));
    }
    finally {
      unlink($profile . '/modules/foo/tests/src/Unit/InSuiteTest.php');
      unlink($profile . '/modules/foo/tests/src/Functional/OutsideTest.php');
      $dirs = [
        '/modules/foo/tests/src/Unit',
        '/modules/foo/tests/src/Functional',
        '/modules/foo/tests/src',
        '/modules/foo/tests',
        '/modules/foo',
        '/modules',
        '',
      ];
      foreach ($dirs as $dir) {
        rmdir($profile . $dir);
      }
    }
  }

  /**
   * Returns the *Test.php files of a profile outside the CI test suites.
   *
   * @param string $profile
   *   Path of the profile.
   *
   * @return string[]
   *   Paths relative to the profile, sorted.
   */
  private function testFilesOutsideCiSuites(string $profile): array {
    $found = [];
    foreach (['modules', 'tests'] as $dir) {
      if (!is_dir($profile . '/' . $dir)) {
        continue;
      }
      $files = new \RegexIterator(
        new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($profile . '/' . $dir, \FilesystemIterator::SKIP_DOTS)),
        '/Test\.php$/'
      );
      foreach ($files as $file) {
        $path = substr($file->getPathname(), strlen($profile) + 1);
        if (!preg_match(self::CI_SUITES, $path) && !preg_match('@/(node_modules|vendor)/@', $path)) {
          $found[] = $path;
        }
      }
    }
    sort($found);
    return $found;
  }

  /**
   * Returns the known cases, as paths relative to the profile.
   *
   * @return string[]
   *   Paths of the files.
   */
  private function knownCases(): array {
    $lines = file(dirname(__DIR__, 2) . '/fixtures/test-files-outside-ci-suites.txt', FILE_IGNORE_NEW_LINES);
    $known = [];
    foreach ($lines as $line) {
      $line = trim($line);
      if ($line !== '' && !str_starts_with($line, '#')) {
        $known[] = trim(explode('|', $line)[0]);
      }
    }
    sort($known);
    return $known;
  }

}
