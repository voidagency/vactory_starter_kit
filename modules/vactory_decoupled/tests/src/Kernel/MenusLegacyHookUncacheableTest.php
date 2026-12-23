<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\PageCache\ResponsePolicyInterface;
use Drupal\KernelTests\KernelTestBase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A legacy hook_menu_api_alter() keeps /_menus uncacheable (Redmine #72868).
 *
 * An implementation without the $cacheability parameter may add data that
 * changes without the menu: until vactory_starter_kit:4.0.0 the answer stays
 * out of the caches, as before 3.4.2, and the implementation is reported.
 * The request goes through the HTTP kernel, to the controller of /_menus.
 *
 * @group vactory_decoupled
 * @group legacy
 */
#[RunTestsInSeparateProcesses]
class MenusLegacyHookUncacheableTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'path_alias',
    'vactory_decoupled_menu_api_legacy_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('path_alias');
    $this->installConfig(['system', 'user']);
    user_role_grant_permissions('anonymous', ['access content']);
    // The module is not enabled (its dependencies are heavy): load its class.
    // The test module declares its route.
    $this->container->get('class_loader')
      ->addPsr4('Drupal\\vactory_decoupled\\', dirname(__DIR__, 3) . '/src');
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Not cacheable, kill switch on, data of the hook sent, usage reported.
   */
  public function testLegacyImplementationKeepsTheAnswerUncacheable(): void {
    $this->expectDeprecation('vactory_decoupled_menu_api_legacy_test: implementing hook_menu_api_alter() without the $cacheability parameter is deprecated in vactory_starter_kit:3.4.2 and is removed from vactory_starter_kit:4.0.0. Add the $cacheability parameter and the cacheability of the added data: until then the menus endpoint is not cached. See https://github.com/voidagency/vactory_starter_kit/pull/1204');

    [$request, $response] = $this->requestMenu();
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $items = json_decode($response->getContent(), TRUE)['items'];
    $this->assertSame(['Legacy test link'], array_column($items, 'title'));
    // Modified by reference through the controller.
    $this->assertSame('added', $items[0]['legacy_value']);

    $this->assertInstanceOf(CacheableResponseInterface::class, $response);
    $this->assertSame(0, $response->getCacheableMetadata()->getCacheMaxAge(), 'Not cacheable.');
    // The page cache ignores the max-age: the kill switch keeps it out.
    $this->assertSame(
      ResponsePolicyInterface::DENY,
      $this->container->get('page_cache_kill_switch')->check($response, $request),
      'Kept out of the page cache.'
    );
  }

  /**
   * Sends GET /_menus for the menu of the test module.
   *
   * @return array
   *   The request and the response.
   */
  protected function requestMenu(): array {
    $request = Request::create('/_menus', 'GET', [
      'menu_name' => 'menu-api-legacy-test',
      '_format' => 'json',
    ]);
    /** @var \Symfony\Component\HttpFoundation\Response $response */
    $response = $this->container->get('http_kernel')->handle($request);
    $this->assertInstanceOf(Response::class, $response);
    return [$request, $response];
  }

}
