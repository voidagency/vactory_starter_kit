<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * No two Drupal packages of the profile install into the same directory.
 *
 * The composer/installers plugin puts a Drupal extension in a directory
 * named after the package name without its vendor (`modules/contrib/{$name}`).
 * Two packages with the same name, such as a drupal.org project and its fork,
 * share that directory: the last one installed overwrites the other, and
 * removing one deletes the code of the other, which stays enabled
 * (Redmine #73012).
 *
 * @group vactory_core
 */
class ComposerInstallPathCollisionTest extends UnitTestCase {

  /**
   * Every Drupal package of the profile lock has its own directory.
   */
  public function testNoSharedInstallDirectory(): void {
    $root = dirname(__DIR__, 5);
    $this->assertFileExists($root . '/composer.lock');
    $lock = json_decode(file_get_contents($root . '/composer.lock'), TRUE, 512, JSON_THROW_ON_ERROR);
    $directories = [];
    foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $package) {
      $type = $package['type'] ?? '';
      if (!str_starts_with($type, 'drupal-') || $type === 'drupal-core') {
        continue;
      }
      $name = $package['extra']['installer-name'] ?? substr($package['name'], strpos($package['name'], '/') + 1);
      $directories[$type . ': ' . $name][] = $package['name'];
    }
    $shared = array_filter($directories, static fn(array $packages): bool => count($packages) > 1);
    $this->assertSame([], array_map(static fn(array $packages): string => implode(', ', $packages), $shared), 'Packages installed into the same directory.');
  }

}
