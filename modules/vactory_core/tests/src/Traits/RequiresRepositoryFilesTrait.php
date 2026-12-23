<?php

namespace Drupal\Tests\vactory_core\Traits;

/**
 * Files of the profile repository that the Composer package leaves out.
 *
 * Paths marked export-ignore in .gitattributes (scripts/stack, scripts/ci...)
 * are not in the archive that Composer installs in the projects. A test that
 * reads one of them is skipped there, and runs in the repository (a git
 * checkout of the profile), where a missing file still fails (Redmine #73256).
 *
 * Guarded by RepositoryFilesInTestsTest: a test of the profile reads such a
 * path through requireRepositoryPath() only.
 */
trait RequiresRepositoryFilesTrait {

  /**
   * Returns the absolute path of a file or directory of the repository.
   *
   * Skips the test when the path is absent from a Composer package of the
   * profile because .gitattributes leaves it out (export-ignore).
   *
   * @param string $path
   *   Path relative to the root of the profile, like "scripts/ci/foo.sh".
   *
   * @return string
   *   Absolute path.
   */
  protected function requireRepositoryPath(string $path): string {
    $root = self::profileRoot();
    $absolute = $root . '/' . $path;
    if (!file_exists($absolute) && !file_exists($root . '/.git') && self::isExportIgnored($root, $path)) {
      $this->markTestSkipped(sprintf('%s absent du paquet composer (export-ignore)', $path));
    }
    return $absolute;
  }

  /**
   * Returns the root of the profile.
   */
  protected static function profileRoot(): string {
    return dirname(__DIR__, 5);
  }

  /**
   * Returns the export-ignore paths of .gitattributes, without leading slash.
   *
   * @return string[]
   *   Paths relative to the root of the profile.
   */
  protected static function exportIgnoredPaths(string $root): array {
    $paths = [];
    $lines = @file($root . '/.gitattributes', FILE_IGNORE_NEW_LINES) ?: [];
    foreach ($lines as $line) {
      if (preg_match('@^\s*/?(\S+)\s+.*\bexport-ignore\b@', $line, $m) && !str_starts_with($m[1], '#')) {
        $paths[] = rtrim($m[1], '/');
      }
    }
    return $paths;
  }

  /**
   * Whether a path is, or is under, an export-ignore path.
   */
  private static function isExportIgnored(string $root, string $path): bool {
    foreach (self::exportIgnoredPaths($root) as $ignored) {
      if ($path === $ignored || str_starts_with($path, $ignored . '/')) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
