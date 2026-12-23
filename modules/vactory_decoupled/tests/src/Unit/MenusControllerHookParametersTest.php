<?php

namespace Drupal\Tests\vactory_decoupled\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\vactory_decoupled\Controller\MenusController;

/**
 * Parameters of the hook_menu_api_alter() implementations (Redmine #72868).
 *
 * An implementation without the fourth parameter ($cacheability) keeps the
 * menus endpoint uncacheable: the count must be right for every form of
 * implementation.
 *
 * @group vactory_decoupled
 * @coversDefaultClass \Drupal\vactory_decoupled\Controller\MenusController
 */
class MenusControllerHookParametersTest extends UnitTestCase {

  /**
   * Procedural, closure, method and magic __call() implementations.
   *
   * @covers ::hookParameterCount
   */
  public function testHookParameterCount(): void {
    $count = new \ReflectionMethod(MenusController::class, 'hookParameterCount');
    $count->setAccessible(TRUE);

    $this->assertSame(3, $count->invoke(NULL, __NAMESPACE__ . '\vsk_test_legacy_menu_api_alter'));
    $this->assertSame(4, $count->invoke(NULL, __NAMESPACE__ . '\vsk_test_menu_api_alter'));
    $this->assertSame(4, $count->invoke(NULL, fn(&$a, $b, $c, $d = NULL) => NULL));
    $this->assertSame(3, $count->invoke(NULL, [new MenuApiAlterHooks(), 'menuApiAlter']));
    $magic = [new MenuApiAlterProceduralCall(), __NAMESPACE__ . '\vsk_test_menu_api_alter'];
    $this->assertSame(4, $count->invoke(NULL, $magic));
  }

}

/**
 * Implementation without $cacheability.
 */
function vsk_test_legacy_menu_api_alter(&$return_array, $link, $menu_name) {
}

/**
 * Implementation with $cacheability.
 */
function vsk_test_menu_api_alter(&$return_array, $link, $menu_name, $cacheability = NULL) {
}

/**
 * Object-oriented implementation.
 */
class MenuApiAlterHooks {

  /**
   * Implementation without $cacheability.
   */
  public function menuApiAlter(&$return_array, $link, $menu_name) {
  }

}

/**
 * Calls a procedural implementation through __call() (Drupal 11.1).
 */
class MenuApiAlterProceduralCall {

  /**
   * Calls the function.
   */
  public function __call($name, $arguments) {
    return $name(...$arguments);
  }

}
