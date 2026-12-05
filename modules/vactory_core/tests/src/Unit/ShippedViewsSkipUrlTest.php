<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * Shipped views do not use the default_argument_skip_url setting.
 *
 * Views removed support for this contextual filter setting in Drupal 11 (the
 * core post-update removes it from active config since Drupal 10.3). A view
 * shipped with it is flagged by upgrade_status and carries a dead setting.
 *
 * @group vactory_core
 */
class ShippedViewsSkipUrlTest extends UnitTestCase {

  /**
   * No views.view.*.yml of the profile sets default_argument_skip_url.
   */
  public function testNoSkipUrlSetting(): void {
    $root = dirname(__DIR__, 5);
    $found = [];
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
      $path = $file->getPathname();
      if (preg_match('@/(\.git|vendor|node_modules)/@', $path) || !preg_match('@/views\.view\.[^/]+\.yml$@', $path)) {
        continue;
      }
      if (str_contains(file_get_contents($path), 'default_argument_skip_url')) {
        $found[] = substr($path, strlen($root) + 1);
      }
    }
    $this->assertSame([], $found, 'Shipped views that still set default_argument_skip_url.');
  }

}
