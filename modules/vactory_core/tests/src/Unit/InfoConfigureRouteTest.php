<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;

/**
 * The "configure" key of every .info.yml of the profile names a known route.
 *
 * "drush en" builds the "Configure" link of each module it installs, and
 * /admin/modules does too: a route that does not exist fails the command
 * after the install (code 1, "Route ... does not exist"), which breaks the
 * deployment scripts (Redmine #72211, #72724).
 *
 * A "configure" route is known when it is declared in a *.routing.yml of the
 * profile or of the core, when it is a route of a contrib module listed in
 * CONTRIB_ROUTES, or when the extension builds its routes in code
 * (route_callbacks in its own *.routing.yml).
 *
 * Known cases are listed, each with its ticket, in
 * tests/fixtures/info-configure-unknown-routes.txt.
 *
 * @group vactory_core
 */
class InfoConfigureRouteTest extends UnitTestCase {

  /**
   * Routes of contrib modules named by a "configure" key of the profile.
   *
   * Route name => contrib module that declares it.
   */
  private const CONTRIB_ROUTES = [
    'onesignal.config_form' => 'onesignal',
  ];

  /**
   * Every "configure" route of the profile is known.
   */
  public function testConfigureRoutesExist(): void {
    $profile = dirname(__DIR__, 5);
    $profile_routes = $this->routingFiles($profile);
    $core_routes = $this->routingFiles($this->root . '/core');
    $this->assertNotEmpty($core_routes, 'No *.routing.yml found in the core.');

    $routes = array_fill_keys(array_keys(self::CONTRIB_ROUTES), TRUE);
    $dynamic = [];
    foreach ([$profile_routes, $core_routes] as $files) {
      foreach ($files as $path) {
        $data = Yaml::decode(file_get_contents($path)) ?: [];
        if (isset($data['route_callbacks'])) {
          $dynamic[dirname($path)] = TRUE;
          unset($data['route_callbacks']);
        }
        $routes += array_fill_keys(array_keys($data), TRUE);
      }
    }

    $found = [];
    $checked = 0;
    foreach ($this->infoFiles($profile) as $path) {
      $info = Yaml::decode(file_get_contents($path)) ?: [];
      if (empty($info['configure'])) {
        continue;
      }
      $checked++;
      if (!isset($routes[$info['configure']]) && !isset($dynamic[dirname($path)])) {
        $found[] = substr($path, strlen($profile) + 1) . ' | ' . $info['configure'];
      }
    }
    $this->assertGreaterThan(0, $checked, 'No "configure" key found in the profile.');

    sort($found);
    $known = $this->knownCases();
    $this->assertSame([], array_values(array_diff($found, $known)), '"configure" keys that name an unknown route: declare the route, remove the key, or list the file with its ticket in tests/fixtures/info-configure-unknown-routes.txt.');
    $this->assertSame([], array_values(array_diff($known, $found)), 'Fixed cases still listed in tests/fixtures/info-configure-unknown-routes.txt: remove them.');
  }

  /**
   * Returns the *.routing.yml files under a directory.
   *
   * @return string[]
   *   Paths of the files.
   */
  private function routingFiles(string $dir): array {
    return $this->filesEndingWith($dir, '.routing.yml');
  }

  /**
   * Returns the *.info.yml files under a directory.
   *
   * @return string[]
   *   Paths of the files, sorted.
   */
  private function infoFiles(string $dir): array {
    $files = $this->filesEndingWith($dir, '.info.yml');
    sort($files);
    return $files;
  }

  /**
   * Returns the files under a directory whose name ends with a suffix.
   *
   * Test modules are left out: they are never installed on a site.
   *
   * @return string[]
   *   Paths of the files.
   */
  private function filesEndingWith(string $dir, string $suffix): array {
    $files = [];
    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
      $path = $file->getPathname();
      if (str_ends_with($path, $suffix) && !preg_match('@/(node_modules|tests|vendor)/@', substr($path, strlen($dir)))) {
        $files[] = $path;
      }
    }
    return $files;
  }

  /**
   * Returns the known cases, as "<path relative to the profile> | <route>".
   *
   * @return string[]
   *   The cases.
   */
  private function knownCases(): array {
    $lines = file(dirname(__DIR__, 2) . '/fixtures/info-configure-unknown-routes.txt', FILE_IGNORE_NEW_LINES);
    $known = [];
    foreach ($lines as $line) {
      $line = trim($line);
      if ($line !== '' && !str_starts_with($line, '#')) {
        $parts = array_map('trim', explode('|', $line));
        $known[] = $parts[0] . ' | ' . $parts[1];
      }
    }
    sort($known);
    return $known;
  }

}
