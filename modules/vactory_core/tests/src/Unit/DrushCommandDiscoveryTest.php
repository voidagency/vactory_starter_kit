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
 * @group vactory_core
 */
class DrushCommandDiscoveryTest extends UnitTestCase {

  /**
   * Commands that must be found, keyed by module path in the profile.
   */
  private const EXPECTED = [
    'modules/vactory_newsletter/modules/vactory_mailchimp_newsletter' => [
      'module' => 'vactory_mailchimp_newsletter',
      'class' => 'Drupal\vactory_mailchimp_newsletter\Drush\Commands\SendNewslettersCommands',
      'command' => 'send_newsletters',
    ],
    'modules/vactory_cloudinary' => [
      'module' => 'vactory_cloudinary',
      'class' => 'Drupal\vactory_cloudinary\Drush\Commands\CloudinaryCommands',
      'command' => 'move-to-cloudinary',
    ],
    'modules/vactory_core' => [
      'module' => 'vactory_core',
      'class' => 'Drupal\vactory_core\Drush\Commands\SvgSanitizeCommands',
      'command' => 'vactory:svg-sanitize',
    ],
  ];

  /**
   * Drush discovers each command class, which it can build and run.
   */
  public function testDrushDiscoversTheCommands(): void {
    $profile = dirname(__DIR__, 5);
    // The discovery reads no state of the service manager.
    $manager = (new \ReflectionClass(ServiceManager::class))->newInstanceWithoutConstructor();
    foreach (self::EXPECTED as $path => $expected) {
      $classes = $manager->discoverModuleCommands(
        [$profile . '/' . $path . '/src/Drush/'],
        '\\Drupal\\' . $expected['module'] . '\\Drush'
      );
      $this->assertContains($expected['class'], $classes, $expected['command'] . ' is not discovered by Drush.');

      // Drush builds it with create(), then reads the @command annotation.
      $class = new \ReflectionClass($expected['class']);
      $this->assertTrue($class->hasMethod('create') && $class->getMethod('create')->isStatic());
      $annotated = FALSE;
      foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
        $annotated = $annotated || str_contains((string) $method->getDocComment(), '@command ' . $expected['command']);
      }
      $this->assertTrue($annotated, $expected['command'] . ' has no @command annotation.');
    }
  }

}
