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
    $profile = dirname(__DIR__, 5);
    $found = [];
    foreach (['modules', 'tests'] as $dir) {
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
    $known = $this->knownCases();
    $this->assertSame([], array_values(array_diff($found, $known)), 'Test files the CI never runs: move them to tests/src/Unit, tests/src/Kernel, tests/src/ExistingSite, tests/src/ExistingSiteJavascript or tests/Functional of a module, or list them with their ticket in tests/fixtures/test-files-outside-ci-suites.txt.');
    $this->assertSame([], array_values(array_diff($known, $found)), 'Fixed cases still listed in tests/fixtures/test-files-outside-ci-suites.txt: remove them.');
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
