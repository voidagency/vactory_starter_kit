<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * The three modules removed in 3.5.0 are gone, views_json_source stays.
 *
 * The modules vactory_redirect, vactory_seo_noindex and
 * vactory_wysiwyg_301to200 left the profile in 3.5.0 (Redmine #71340, #71341,
 * #71342). The profile no longer ships them, nothing in it depends on them,
 * and the cleanup of the sites that still list them lives in
 * RemovedModulesCleaner (see RemovedModulesUpdateTest).
 *
 * The package drupal/views_json_source, which vactory_wysiwyg_301to200
 * needed, stays required until the sites that enabled it are surveyed:
 * without its code, such a site would stop at the next update that installs
 * a module ("The module views_json_source does not exist").
 *
 * @group vactory_core
 */
class RemovedModulesTest extends UnitTestCase {

  /**
   * Modules removed.
   */
  private const REMOVED = [
    'vactory_redirect',
    'vactory_seo_noindex',
    'vactory_wysiwyg_301to200',
  ];

  /**
   * Package kept in the profile until the sites are surveyed.
   */
  private const KEPT_PACKAGE = 'drupal/views_json_source';

  /**
   * Files that name them on purpose: the cleanup of the sites.
   */
  private const CLEANUP = [
    'modules/vactory_core/src/Update/RemovedModulesCleaner.php',
    'modules/vactory_core/vactory_core.install',
  ];

  /**
   * The profile no longer ships the three modules.
   */
  public function testModulesAreNotShipped(): void {
    $profile = dirname(__DIR__, 5);
    foreach (self::REMOVED as $module) {
      $this->assertDirectoryDoesNotExist($profile . '/modules/' . $module);
    }
  }

  /**
   * No file of the profile, outside the cleanup, names the three modules.
   */
  public function testNothingDependsOnThem(): void {
    $profile = dirname(__DIR__, 5);
    $skipped = ['.git', 'vendor', 'node_modules', 'tests'];
    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveCallbackFilterIterator(
        new \RecursiveDirectoryIterator($profile, \FilesystemIterator::SKIP_DOTS),
        static fn (\SplFileInfo $file) => !$file->isDir() || !in_array($file->getFilename(), $skipped, TRUE)
      )
    );
    $found = [];
    foreach ($iterator as $file) {
      $relative = substr($file->getPathname(), strlen($profile) + 1);
      if (!preg_match('/\.(php|module|inc|install|profile|yml|json|twig)$/', $relative)
        || in_array($relative, self::CLEANUP, TRUE)
        || $relative === 'composer.lock') {
        continue;
      }
      $content = file_get_contents($file->getPathname());
      foreach (self::REMOVED as $name) {
        if (str_contains($content, $name)) {
          $found[] = $relative . ' (' . $name . ')';
        }
      }
    }
    $this->assertSame([], $found, "Removed modules still named:\n" . implode("\n", $found));
  }

  /**
   * The package views_json_source is still required and locked.
   *
   * It may leave the profile in a later version, after a survey of the sites
   * that enabled it: remove this test then, with the package.
   */
  public function testViewsJsonSourceIsStillRequired(): void {
    $profile = dirname(__DIR__, 5);
    $composer = json_decode(file_get_contents($profile . '/composer.json'), TRUE);
    $this->assertArrayHasKey(self::KEPT_PACKAGE, $composer['require']);
    $lock = json_decode(file_get_contents($profile . '/composer.lock'), TRUE);
    $locked = array_column($lock['packages'], 'name');
    $this->assertContains(self::KEPT_PACKAGE, $locked);
  }

}
