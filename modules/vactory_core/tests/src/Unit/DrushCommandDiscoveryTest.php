<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;
use Drush\Runtime\ServiceManager;

/**
 * Checks that Drush finds the commands of the profile (Redmine #71531).
 *
 * Uses the discovery of Drush itself (ServiceManager::discoverModuleCommands,
 * called by Drush for each enabled module with <module>/src/Drush/), so the
 * test does not need the modules enabled on a site.
 *
 * Every file of the profile that declares a command is checked (Redmine
 * #71774): a command class outside src/Drush/Commands is not found, and one
 * whose constructor needs services but has no static create() is dropped by
 * Drush without an error.
 *
 * @group vactory_core
 */
class DrushCommandDiscoveryTest extends UnitTestCase {

  /**
   * Commands of the profile and their aliases: public names, unchanged.
   */
  private const EXPECTED = [
    'send_newsletters' => ['send_newsletters'],
    'move-to-cloudinary' => ['mtc'],
    'vactory:svg-sanitize' => [],
    'vactory:link-uri-fix' => [],
    'vactory-core:opcache-reset-token' => [],
    'run-reminder-queue' => ['rrq'],
    'templates-generator' => ['tg'],
    'vactory-sso:unverified-emails' => ['vsso-ue'],
    'df-settings-examples-section' => ['vses'],
    'clear-expired-notifications' => ['cen'],
    'vactory-migrate-rollback' => ['vmr'],
    'vactory-migrate-import' => ['vmim'],
    'vactory_diff_config_compare' => ['vf-compare'],
    'vactory_diff_content_fetch' => ['vcd-fetch'],
    'vactory-decoupled:front-client-scopes' => [],
  ];

  /**
   * Drush discovers each command class, which it can build and run.
   */
  public function testDrushDiscoversTheCommands(): void {
    $profile = dirname(__DIR__, 5);
    // The discovery reads no state of the service manager.
    $manager = (new \ReflectionClass(ServiceManager::class))->newInstanceWithoutConstructor();
    $found = [];
    $problems = [];
    foreach ($this->commandFiles($profile . '/modules') as $file) {
      $class = $this->className($file);
      [$module, $module_path] = $this->module($file);
      $discovered = $manager->discoverModuleCommands([$module_path . '/src/Drush/'], '\\Drupal\\' . $module . '\\Drush');
      $relative = substr($file, strlen($profile) + 1);
      if (!in_array($class, $discovered, TRUE)) {
        $problems[] = $relative . ': not discovered by Drush (declare it in src/Drush/Commands).';
        continue;
      }
      if (!$this->canBeBuilt($class)) {
        $problems[] = $relative . ': no static create() although its constructor needs arguments.';
      }
      $found += $this->annotatedCommands($class);
    }
    $this->assertSame([], $problems);
    ksort($found);
    $expected = self::EXPECTED;
    ksort($expected);
    $this->assertSame($expected, $found, 'Command names and aliases are public: keep them.');
  }

  /**
   * Files of the profile that declare a Drush command.
   */
  private function commandFiles(string $dir): array {
    $files = [];
    $iterator = new \RegexIterator(
      new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)),
      '/\.php$/'
    );
    foreach ($iterator as $file) {
      $path = $file->getPathname();
      if (!str_contains($path, '/tests/') && preg_match('/@command\s|#\[CLI\\\\Command/', file_get_contents($path))) {
        $files[] = $path;
      }
    }
    sort($files);
    return $files;
  }

  /**
   * Fully qualified name of the class declared in a file.
   */
  private function className(string $file): string {
    $code = file_get_contents($file);
    preg_match('/^namespace\s+([^;]+);/m', $code, $namespace);
    preg_match('/^(?:final\s+|abstract\s+)?class\s+(\w+)/m', $code, $class);
    return $namespace[1] . '\\' . $class[1];
  }

  /**
   * Machine name and path of the module that holds a file.
   */
  private function module(string $file): array {
    $dir = dirname($file);
    while (!glob($dir . '/*.info.yml')) {
      $dir = dirname($dir);
    }
    return [basename(glob($dir . '/*.info.yml')[0], '.info.yml'), $dir];
  }

  /**
   * Drush can build the class: create() or a constructor without arguments.
   */
  private function canBeBuilt(string $class): bool {
    $reflection = new \ReflectionClass($class);
    if ($reflection->hasMethod('create') && $reflection->getMethod('create')->isStatic()) {
      return TRUE;
    }
    $constructor = $reflection->getConstructor();
    return !$constructor || $constructor->getNumberOfRequiredParameters() === 0;
  }

  /**
   * Commands and aliases declared by the @command annotations of a class.
   */
  private function annotatedCommands(string $class): array {
    $commands = [];
    foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
      $doc = (string) $method->getDocComment();
      if (preg_match('/@command\s+(\S+)/', $doc, $command)) {
        preg_match('/@aliases\s+(.+)$/m', $doc, $aliases);
        $commands[$command[1]] = isset($aliases[1]) ? preg_split('/[\s,]+/', trim($aliases[1])) : [];
      }
    }
    return $commands;
  }

}
