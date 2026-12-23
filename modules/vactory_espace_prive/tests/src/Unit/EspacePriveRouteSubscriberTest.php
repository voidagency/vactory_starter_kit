<?php

namespace Drupal\Tests\vactory_espace_prive\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Routing\RouteBuildEvent;
use Drupal\Tests\UnitTestCase;
use Drupal\vactory_espace_prive\Routing\EspacePriveRouteSubscriber;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The paths of the private space, set on the user routes.
 *
 * @coversDefaultClass \Drupal\vactory_espace_prive\Routing\EspacePriveRouteSubscriber
 * @group vactory_espace_prive
 */
class EspacePriveRouteSubscriberTest extends UnitTestCase {

  /**
   * Alters the login routes with the given path_login, as the router does.
   *
   * @return array{0: string, 1: string[]}
   *   The path of user.login, and the PHP deprecations raised.
   */
  protected function alterLogin(mixed $path_login): array {
    $container = new ContainerBuilder();
    $container->set('config.factory', $this->getConfigFactoryStub([
      'vactory_espace_prive.settings' => ['path_login' => $path_login],
    ]));
    \Drupal::setContainer($container);

    $collection = new RouteCollection();
    $collection->add('user.login', new Route('/user/login'));
    $collection->add('vactory_espace_prive.login', new Route('/espace-prive/login'));

    $deprecations = [];
    set_error_handler(function (int $errno, string $message) use (&$deprecations) {
      $deprecations[] = $message;
      return TRUE;
    }, E_DEPRECATED);
    try {
      (new EspacePriveRouteSubscriber())->onAlterRoutes(new RouteBuildEvent($collection));
    }
    finally {
      restore_error_handler();
    }
    return [$collection->get('user.login')->getPath(), $deprecations];
  }

  /**
   * A path without leading slash gets one; one with it is kept.
   */
  public function testPathGetsLeadingSlash(): void {
    $this->assertSame(['/mon-compte/connexion', []], $this->alterLogin('mon-compte/connexion'));
    $this->assertSame(['/mon-compte/connexion', []], $this->alterLogin('/mon-compte/connexion'));
  }

  /**
   * A path missing from the settings gives "/", as before, without deprecation.
   *
   * Redmine #73059: strpos() on NULL, deprecated since PHP 8.1.
   */
  public function testMissingPathWithoutDeprecation(): void {
    $this->assertSame(['/', []], $this->alterLogin(NULL));
  }

}
