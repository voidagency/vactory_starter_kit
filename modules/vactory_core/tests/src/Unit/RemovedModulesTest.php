<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * The three removed modules are gone, and so is views_json_source.
 *
 * The modules vactory_redirect, vactory_seo_noindex and
 * vactory_wysiwyg_301to200 left the profile (Redmine #71340, #71341, #71342).
 * The profile no longer ships them, nothing in it depends on them,
 * and the cleanup of the sites that still list them lives in
 * RemovedModulesCleaner (see RemovedModulesUpdateTest).
 *
 * The package drupal/views_json_source, which only vactory_wysiwyg_301to200
 * needed, is no longer required either (Redmine #72991): the survey of the
 * sites found it enabled nowhere. Update 10005 of vactory_core uninstalls it
 * where no view uses it (see ViewsJsonSourceRemoverTest).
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
   * Package that only vactory_wysiwyg_301to200 needed.
   */
  private const REMOVED_PACKAGE = 'drupal/views_json_source';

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
   * The package views_json_source is neither required nor locked.
   */
  public function testViewsJsonSourceIsNotRequired(): void {
    $profile = dirname(__DIR__, 5);
    $composer = json_decode(file_get_contents($profile . '/composer.json'), TRUE);
    $this->assertArrayNotHasKey(self::REMOVED_PACKAGE, $composer['require']);
    $this->assertArrayNotHasKey(self::REMOVED_PACKAGE, $composer['require-dev'] ?? []);
    $lock = json_decode(file_get_contents($profile . '/composer.lock'), TRUE);
    $locked = array_column([...$lock['packages'], ...($lock['packages-dev'] ?? [])], 'name');
    $this->assertNotContains(self::REMOVED_PACKAGE, $locked);
  }

}
