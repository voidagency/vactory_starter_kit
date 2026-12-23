<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * Checks how the modules of the profile declare their Drush commands.
 *
 * Drush 12 and 13 no longer read the drush.command tag of a service in a
 * module *.services.yml file: such a command is "not defined". Commands are
 * declared in src/Drush/Commands (static create()), not in a drush.services.yml
 * file either (Redmine #71774). Drush 9 and later no longer read a *.drush.inc
 * file (hook_drush_command(), format of Drush 8): its commands do not exist
 * (Redmine #72862, #73150).
 *
 * @group vactory_core
 */
class DrushCommandDeclarationTest extends UnitTestCase {

  /**
   * No module services file tags a service as a Drush command.
   */
  public function testNoDrushCommandTagInModuleServices(): void {
    $profile = dirname(__DIR__, 5);
    $found = [];
    $files = new \RegexIterator(
      new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($profile . '/modules', \FilesystemIterator::SKIP_DOTS)),
      '/\.services\.yml$/'
    );
    foreach ($files as $file) {
      $path = $file->getPathname();
      if (basename($path) === 'drush.services.yml') {
        continue;
      }
      if (preg_match('/name:\s*drush\.command\b/', file_get_contents($path))) {
        $found[] = substr($path, strlen($profile) + 1);
      }
    }
    $this->assertSame([], $found, 'Declare Drush commands in src/Drush/Commands, not with the drush.command tag.');
  }

  /**
   * No module of the profile declares a command in a *.drush.inc file.
   */
  public function testNoDrushIncFile(): void {
    $profile = dirname(__DIR__, 5);
    $found = [];
    $files = new \RegexIterator(
      new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($profile . '/modules', \FilesystemIterator::SKIP_DOTS)),
      '/\.drush\.inc$/'
    );
    foreach ($files as $file) {
      $found[] = substr($file->getPathname(), strlen($profile) + 1);
    }
    sort($found);
    // Removed by PR #1278 (Redmine #72862).
    $found = array_values(array_diff($found, ['modules/vactory_core/vactory_core.drush.inc']));
    $this->assertSame([], $found, 'Drush 9 and later do not read *.drush.inc: declare the command in src/Drush/Commands, or remove it.');
  }

  /**
   * No module of the profile ships a drush.services.yml file (#71774).
   *
   * Drush 13 still reads it, through a legacy instantiator deprecated since
   * Drush 12; its services are not in the Drupal container, and Drush 14 drops
   * the format.
   */
  public function testNoDrushServicesFile(): void {
    $profile = dirname(__DIR__, 5);
    $found = [];
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($profile . '/modules', \FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
      if ($file->getFilename() === 'drush.services.yml') {
        $found[] = substr($file->getPathname(), strlen($profile) + 1);
      }
    }
    sort($found);
    $this->assertSame([], $found, 'Declare Drush commands in src/Drush/Commands (static create()), not in drush.services.yml.');
  }

}
