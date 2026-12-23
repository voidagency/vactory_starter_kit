<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * The removed modules are gone, and so are the packages only they needed.
 *
 * The modules vactory_redirect, vactory_seo_noindex and
 * vactory_wysiwyg_301to200 left the profile (Redmine #71340, #71341, #71342),
 * and so did vactory_decoupled_search_ai (Redmine #71102). The profile no
 * longer ships them, nothing in it depends on them, and the cleanup of the
 * sites that still list them lives in RemovedModulesCleaner (see
 * RemovedModulesUpdateTest).
 *
 * The package drupal/views_json_source, which only vactory_wysiwyg_301to200
 * needed, is no longer required either (Redmine #72991): the survey of the
 * sites found it enabled nowhere. Update 10006 of vactory_core uninstalls it
 * where no view uses it (see ViewsJsonSourceRemoverTest).
 *
 * The packages drupal/openai and voidagency/search_api_ai, which only
 * vactory_decoupled_search_ai needed, are no longer required (Redmine #71102).
 * Update 10007 of vactory_core removes their modules whose code is gone (see
 * SearchAiPackagesRemoverTest).
 *
 * @group vactory_core
 */
class RemovedModulesTest extends UnitTestCase {

  /**
   * Modules removed, with their former directory in the profile.
   */
  private const REMOVED = [
    'vactory_redirect' => 'modules/vactory_redirect',
    'vactory_seo_noindex' => 'modules/vactory_seo_noindex',
    'vactory_wysiwyg_301to200' => 'modules/vactory_wysiwyg_301to200',
    'vactory_decoupled_search_ai' => 'modules/vactory_decoupled/modules/vactory_decoupled_search/modules/vactory_decoupled_search_ai',
  ];

  /**
   * Packages that only removed modules needed.
   */
  private const REMOVED_PACKAGES = [
    'drupal/views_json_source',
    'drupal/openai',
    'voidagency/search_api_ai',
  ];

  /**
   * Files that name them on purpose: the cleanup of the sites.
   */
  private const CLEANUP = [
    'modules/vactory_core/src/Update/RemovedModulesCleaner.php',
    'modules/vactory_core/src/Update/SearchAiPackagesRemover.php',
    'modules/vactory_core/vactory_core.install',
  ];

  /**
   * The profile no longer ships the removed modules.
   */
  public function testModulesAreNotShipped(): void {
    $profile = dirname(__DIR__, 5);
    foreach (self::REMOVED as $directory) {
      $this->assertDirectoryDoesNotExist($profile . '/' . $directory);
    }
  }

  /**
   * No file of the profile, outside the cleanup, names the removed modules.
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
      foreach (array_keys(self::REMOVED) as $name) {
        if (str_contains($content, $name)) {
          $found[] = $relative . ' (' . $name . ')';
        }
      }
    }
    $this->assertSame([], $found, "Removed modules still named:\n" . implode("\n", $found));
  }

  /**
   * The packages are neither required, patched nor locked.
   */
  public function testRemovedPackagesAreNotRequired(): void {
    $profile = dirname(__DIR__, 5);
    $composer = json_decode(file_get_contents($profile . '/composer.json'), TRUE);
    $lock = json_decode(file_get_contents($profile . '/composer.lock'), TRUE);
    $locked = array_column([...$lock['packages'], ...($lock['packages-dev'] ?? [])], 'name');
    foreach (self::REMOVED_PACKAGES as $package) {
      $this->assertArrayNotHasKey($package, $composer['require'], $package);
      $this->assertArrayNotHasKey($package, $composer['require-dev'] ?? [], $package);
      $this->assertArrayNotHasKey($package, $composer['extra']['patches'] ?? [], $package);
      $this->assertNotContains($package, $locked, $package);
    }
  }

}
