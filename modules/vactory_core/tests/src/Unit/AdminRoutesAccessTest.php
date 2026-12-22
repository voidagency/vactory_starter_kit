<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;

/**
 * No administration route of the profile is open to every visitor.
 *
 * An administration route (path under /admin, or "_admin_route" option) asks
 * for more than the right to read the site: "_access: 'TRUE'", no requirement
 * at all, or the "access content" permission alone are refused (Redmine
 * #73078).
 *
 * @group vactory_core
 */
class AdminRoutesAccessTest extends UnitTestCase {

  /**
   * Requirements that say nothing about the rights of the account.
   */
  private const NOT_AN_ACCESS_CHECK = ['_format', '_method', '_content_type_format', '_csrf_token'];

  /**
   * Every administration route of the profile checks the account.
   */
  public function testAdministrationRoutesCheckTheAccount(): void {
    $profile = dirname(__DIR__, 5);
    $open = [];
    $checked = 0;
    foreach ($this->routingFiles($profile) as $path) {
      foreach (Yaml::decode(file_get_contents($path)) ?: [] as $name => $route) {
        if (!is_array($route) || !isset($route['path']) || !$this->isAdministrationRoute($route)) {
          continue;
        }
        $checked++;
        if ($this->isOpen($route)) {
          $open[] = substr($path, strlen($profile) + 1) . ' | ' . $name;
        }
      }
    }
    $this->assertGreaterThan(0, $checked, 'No administration route found in the profile.');
    sort($open);
    $this->assertSame([], $open, 'Administration routes open to every visitor: ask for an administration permission, a role or a custom access check.');
  }

  /**
   * The check itself: what is open, and what is not.
   */
  public function testOpenRequirements(): void {
    $this->assertTrue($this->isOpen(['path' => '/admin/a', 'requirements' => ['_access' => 'TRUE']]));
    $this->assertTrue($this->isOpen(['path' => '/admin/a', 'requirements' => ['_access' => 'TRUE', '_format' => 'json']]));
    $this->assertTrue($this->isOpen(['path' => '/admin/a']));
    $this->assertTrue($this->isOpen(['path' => '/admin/a', 'requirements' => ['_permission' => 'access content']]));
    $this->assertFalse($this->isOpen(['path' => '/admin/a', 'requirements' => ['_permission' => 'administer nodes']]));
    $this->assertFalse($this->isOpen(['path' => '/admin/a', 'requirements' => ['_role' => 'administrator']]));
    $this->assertFalse($this->isOpen([
      'path' => '/admin/a',
      'requirements' => [
        '_permission' => 'access content',
        '_custom_access' => 'Some\Class::access',
      ],
    ]));
    $this->assertTrue($this->isAdministrationRoute(['path' => '/a', 'options' => ['_admin_route' => TRUE]]));
    $this->assertFalse($this->isAdministrationRoute(['path' => '/administration']));
  }

  /**
   * Whether a route is an administration route.
   */
  private function isAdministrationRoute(array $route): bool {
    return (bool) preg_match('@^/admin(/|$)@', $route['path'])
      || filter_var($route['options']['_admin_route'] ?? FALSE, FILTER_VALIDATE_BOOLEAN);
  }

  /**
   * Whether every visitor can reach a route.
   */
  private function isOpen(array $route): bool {
    $requirements = array_diff_key($route['requirements'] ?? [], array_flip(self::NOT_AN_ACCESS_CHECK));
    if (strtoupper((string) ($requirements['_access'] ?? '')) === 'TRUE') {
      unset($requirements['_access']);
    }
    if (($requirements['_permission'] ?? '') === 'access content') {
      unset($requirements['_permission']);
    }
    return $requirements === [];
  }

  /**
   * Returns the *.routing.yml files of the profile, test modules left out.
   *
   * @return string[]
   *   Paths of the files.
   */
  private function routingFiles(string $dir): array {
    $files = [];
    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
      $path = $file->getPathname();
      if (str_ends_with($path, '.routing.yml') && !preg_match('@/(node_modules|tests|vendor)/@', substr($path, strlen($dir)))) {
        $files[] = $path;
      }
    }
    return $files;
  }

}
