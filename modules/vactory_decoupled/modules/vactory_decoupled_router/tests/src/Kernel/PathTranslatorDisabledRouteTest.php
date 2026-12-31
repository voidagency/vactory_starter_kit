<?php

namespace Drupal\Tests\vactory_decoupled_router\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\vactory_decoupled_router\Entity\Route;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A disabled system route is not resolved by the router (Redmine #73606).
 *
 * @coversDefaultClass \Drupal\vactory_decoupled_router\Controller\PathTranslator
 * @group vactory_decoupled_router
 */
#[RunTestsInSeparateProcesses]
class PathTranslatorDisabledRouteTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'file',
    'link',
    'path',
    'path_alias',
    'redirect',
    'serialization',
    'jsonapi',
    'jsonapi_test_resource_type_building',
    'vactory_decoupled_router',
  ];

  /**
   * The error page.
   *
   * @var \Drupal\node\NodeInterface
   */
  protected $errorPage;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The controller reads a constant of vactory_decoupled, not installed
    // here for its many dependencies.
    $this->classLoader->addPsr4('Drupal\\vactory_decoupled\\', dirname(__DIR__, 5) . '/src');
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('redirect');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'node', 'filter', 'vactory_decoupled_router']);
    // The requests are anonymous.
    $anonymous = $this->container->get('entity_type.manager')->getStorage('user_role')->load('anonymous');
    $anonymous->grantPermission('access content')->save();

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->errorPage = Node::create(['type' => 'page', 'title' => 'Not found', 'status' => 1]);
    $this->errorPage->save();
    $login_page = Node::create(['type' => 'page', 'title' => 'Login', 'status' => 1]);
    $login_page->save();
    Route::create([
      'id' => 'error_page',
      'label' => 'Error page',
      'path' => '/node/' . $this->errorPage->id(),
      'alias' => '/error',
    ])->save();
    Route::create([
      'id' => 'account_login',
      'label' => 'Login',
      'path' => '/node/' . $login_page->id(),
      'alias' => '/account/login',
    ])->save();
  }

  /**
   * Requests the router as the front does, through the HTTP kernel.
   *
   * @param string $path
   *   The path to translate.
   */
  protected function translate(string $path): Response {
    $request = Request::create('/api/router', 'GET', ['path' => $path, '_format' => 'json']);
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * Creates a system route with the given status.
   *
   * @param bool $status
   *   The enabled/disabled status of the route.
   *
   * @return \Drupal\vactory_decoupled_router\Entity\Route
   *   The saved route.
   */
  protected function createRoute(bool $status): Route {
    $page = Node::create(['type' => 'page', 'title' => 'Disabled route', 'status' => 1]);
    $page->save();
    $route = Route::create([
      'id' => 'disabled_route_test',
      'label' => 'Disabled route test',
      'path' => '/node/' . $page->id(),
      'alias' => '/disabled-page',
    ]);
    $route->setStatus($status);
    $route->save();
    return $route;
  }

  /**
   * An enabled system route is resolved, as before.
   */
  public function testEnabledRouteIsResolved(): void {
    $this->createRoute(TRUE);
    $data = json_decode((string) $this->translate('/disabled-page')->getContent(), TRUE);
    $this->assertSame(200, $data['status']);
    $this->assertSame('disabled_route_test', $data['system']['_route']);
  }

  /**
   * A disabled system route gives the error page with a 404 status.
   */
  public function testDisabledRouteIsNotResolved(): void {
    $route = $this->createRoute(FALSE);
    // The disabled status is kept: the state survives a save and a reload.
    $this->assertFalse($route->status());
    $this->assertFalse(Route::load('disabled_route_test')->status());
    $response = $this->translate('/disabled-page');
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $data = json_decode((string) $response->getContent(), TRUE);
    $this->assertSame(404, $data['status']);
    $this->assertSame($this->errorPage->uuid(), $data['entity']['uuid']);
    $this->assertSame(['_route' => 'error_page'], $data['system']);
  }

}
