<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * vactory_redirect, vactory_seo_noindex and vactory_wysiwyg_301to200 are gone.
 *
 * The three modules left the profile in 3.5.0 (Redmine #71340, #71341,
 * #71342), with drupal/views_json_source, which only the last one used. The
 * profile no longer ships them, nothing in it depends on them, and the
 * cleanup of the sites that still list them lives in
 * RemovedModulesCleaner (see RemovedModulesUpdateTest).
 *
 * @group vactory_core
 */
class RemovedModulesTest extends UnitTestCase {

  /**
   * Modules and package removed.
   */
  private const REMOVED = [
    'vactory_redirect',
    'vactory_seo_noindex',
    'vactory_wysiwyg_301to200',
    'views_json_source',
  ];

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
    foreach (array_slice(self::REMOVED, 0, 3) as $module) {
      $this->assertDirectoryDoesNotExist($profile . '/modules/' . $module);
    }
  }

  /**
   * No file of the profile, outside the cleanup, names them or the package.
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
   * The package is neither required by composer.json nor locked.
   */
  public function testPackageIsNotRequired(): void {
    $profile = dirname(__DIR__, 5);
    $composer = json_decode(file_get_contents($profile . '/composer.json'), TRUE);
    $this->assertArrayNotHasKey('drupal/views_json_source', $composer['require']);
    $lock = json_decode(file_get_contents($profile . '/composer.lock'), TRUE);
    $locked = array_column($lock['packages'], 'name');
    $this->assertNotContains('drupal/views_json_source', $locked);
  }

}
