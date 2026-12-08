<?php

namespace Drupal\Tests\vactory_decoupled\Unit;

use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Url;
use Drupal\path_alias\AliasManagerInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\vactory_decoupled\Controller\MenusController;

/**
 * Tests the homepage alias added to menu links (MENU_USE_HP_ALIAS).
 *
 * @coversDefaultClass \Drupal\vactory_decoupled\Controller\MenusController
 * @group vactory_decoupled
 */
class MenusControllerHomepageAliasTest extends UnitTestCase {

  /**
   * Builds the controller with a homepage nid and an alias manager.
   */
  protected function controller(?string $homepage_nid): MenusController {
    $alias_manager = $this->createMock(AliasManagerInterface::class);
    $alias_manager->method('getAliasByPath')
      ->willReturnCallback(fn(string $path, ?string $langcode) => "/alias-of{$path}-{$langcode}");
    $controller = $this->getMockBuilder(MenusController::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['getHomepageNid'])
      ->getMock();
    $controller->method('getHomepageNid')->willReturn($homepage_nid);
    $property = new \ReflectionProperty(MenusController::class, 'pathAlias');
    $property->setValue($controller, $alias_manager);
    return $controller;
  }

  /**
   * Calls the protected getHomepageAlias().
   */
  protected function alias(MenusController $controller, array $item_value): ?string {
    $method = new \ReflectionMethod(MenusController::class, 'getHomepageAlias');
    return $method->invoke($controller, $item_value, $this->createMock(ImmutableConfig::class), 'fr');
  }

  /**
   * Builds a routed URL mock.
   */
  protected function routedUrl(array $parameters): Url {
    $url = $this->createMock(Url::class);
    $url->method('isRouted')->willReturn(TRUE);
    $url->method('getRouteParameters')->willReturn($parameters);
    return $url;
  }

  /**
   * A link to the homepage node gets the homepage alias.
   *
   * @covers ::getHomepageAlias
   */
  public function testLinkToHomepageGetsAlias(): void {
    $item = ['url' => $this->routedUrl(['node' => '5'])];
    $this->assertSame('/alias-of/node/5-fr', $this->alias($this->controller('5'), $item));
  }

  /**
   * Other links get no alias.
   *
   * @covers ::getHomepageAlias
   */
  public function testOtherLinksGetNoAlias(): void {
    $controller = $this->controller('5');
    $this->assertNull($this->alias($controller, ['url' => $this->routedUrl(['node' => '6'])]));
    $this->assertNull($this->alias($controller, ['url' => $this->routedUrl(['taxonomy_term' => '5'])]));
    $this->assertNull($this->alias($controller, []));
    $external = $this->createMock(Url::class);
    $external->method('isRouted')->willReturn(FALSE);
    $this->assertNull($this->alias($controller, ['url' => $external]));
    // The homepage nid is compared strictly, as before (Redmine #72268).
    $this->assertNull($this->alias($controller, ['url' => $this->routedUrl(['node' => 5])]));
    $this->assertNull($this->alias($this->controller(NULL), ['url' => $this->routedUrl(['node' => '5'])]));
  }

}
