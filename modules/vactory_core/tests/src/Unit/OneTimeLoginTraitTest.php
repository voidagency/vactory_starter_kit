<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\Tests\vactory_core\Traits\OneTimeLoginTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Drupal\Tests\vactory_content_inline_edit\ExistingSite\InlineEditAccessTest;
use Drupal\Tests\vactory_decoupled\ExistingSite\MenusEndpointTest;
use Drupal\Tests\vactory_rate\ExistingSite\RateRouteAccessTest;

/**
 * The one-time login of the ExistingSite tests lives in one shared trait.
 *
 * The loginAs() method was copied in the test classes because drupalLogin()
 * redirects to the front, which is not there during the tests (Redmine
 * #71449). The copy is now the trait of vactory_core, in the tests/src/Traits
 * namespace the ExistingSite bootstrap registers for cross-suite trait code.
 *
 * @group vactory_core
 */
class OneTimeLoginTraitTest extends UnitTestCase {

  /**
   * The shared trait provides the one-time login.
   */
  public function testTraitProvidesLoginAs(): void {
    $this->assertTrue(method_exists(OneTimeLoginTrait::class, 'loginAs'));
  }

  /**
   * The ExistingSite tests that log in use the shared trait, not a copy.
   */
  #[DataProvider('existingSiteTestClasses')]
  public function testClassesUseTheSharedTrait(string $class): void {
    $this->assertTrue(class_exists($class), $class . ' is loadable.');
    $this->assertContains(
      OneTimeLoginTrait::class,
      $this->allTraits($class),
      $class . ' uses the shared trait.'
    );
    $file = (string) (new \ReflectionClass($class))->getFileName();
    $this->assertStringNotContainsString(
      'function loginAs',
      (string) file_get_contents($file),
      $class . ' does not define its own loginAs().'
    );
  }

  /**
   * The traits a class uses, the traits of those traits included.
   *
   * @return string[]
   *   Trait names.
   */
  protected function allTraits(string $class): array {
    $traits = [];
    $queue = (new \ReflectionClass($class))->getTraitNames();
    while ($queue) {
      $trait = array_shift($queue);
      if (in_array($trait, $traits, TRUE)) {
        continue;
      }
      $traits[] = $trait;
      $queue = array_merge($queue, (new \ReflectionClass($trait))->getTraitNames());
    }
    return $traits;
  }

  /**
   * Test classes that log in with loginAs().
   *
   * @return array
   *   Class names keyed by a short name.
   */
  public static function existingSiteTestClasses(): array {
    return [
      'rate' => [RateRouteAccessTest::class],
      'menus' => [MenusEndpointTest::class],
      'inline edit' => [InlineEditAccessTest::class],
    ];
  }

}
