<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;

/**
 * No config/install of the profile needs a body storage of core.
 *
 * Drupal 11 core no longer ships field.storage.node.body nor
 * field.storage.block_content.body (Drupal 10 ships them with node and
 * block_content). A module whose config/install depends on them cannot be
 * installed in Drupal 11 (UnmetDependenciesException). The module ships the
 * storage, the body field and the config that uses it in config/optional:
 * an existing storage is kept (Redmine #72201).
 *
 * @group vactory_core
 */
class CoreBodyStorageDependencyTest extends UnitTestCase {

  /**
   * Storages no longer shipped by Drupal 11 core.
   */
  private const STORAGES = [
    'field.storage.node.body',
    'field.storage.block_content.body',
  ];

  /**
   * No config/install file depends on a body storage; optional ones ship it.
   */
  public function testNoInstallConfigNeedsCoreBodyStorage(): void {
    $profile = dirname(__DIR__, 5);
    $found = [];
    $missing_storage = [];
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($profile, \FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
      $path = $file->getPathname();
      if (!preg_match('@/config/(install|optional)/[^/]+\.yml$@', $path, $match) || preg_match('@/(\.git|vendor|node_modules|tests)/@', $path)) {
        continue;
      }
      $config = Yaml::decode(file_get_contents($path));
      $needed = array_intersect(self::STORAGES, $config['dependencies']['config'] ?? []);
      $relative = substr($path, strlen($profile) + 1);
      if ($needed && $match[1] === 'install') {
        $found[] = $relative;
      }
      foreach ($needed as $storage) {
        if (!file_exists(dirname($path) . '/' . $storage . '.yml')) {
          $missing_storage[] = "$relative ($storage)";
        }
      }
    }
    sort($found);
    sort($missing_storage);
    $this->assertSame([], $found, 'config/install files that need a body storage of core: move them, and the config that depends on them, to config/optional with the storage.');
    $this->assertSame([], $missing_storage, 'config/optional files that need a body storage of core the module does not ship in config/optional.');
  }

}
