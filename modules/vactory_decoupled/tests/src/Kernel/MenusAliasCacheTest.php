<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\PageCache\ChainRequestPolicy;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\path_alias\Entity\PathAlias;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * The menus endpoint follows an alias changed alone (Redmine #73224).
 *
 * The answer of /_menus is cached (Redmine #72868) with the list tag of the
 * aliases. It was "path_alias_list", which nothing invalidates: the list tag
 * of the aliases is "route_match". An alias changed without saving its page
 * left the old URL in the menu. The request goes through the HTTP kernel,
 * with the dynamic page cache on (core refuses it on the command line,
 * allowed here).
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class MenusAliasCacheTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'node',
    'path_alias',
    'dynamic_page_cache',
    'vactory_decoupled_menus_test',
  ];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    // Core refuses the dynamic page cache on the command line.
    $container->getDefinition('dynamic_page_cache_request_policy')
      ->setClass(ChainRequestPolicy::class)
      ->setArguments([]);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'node', 'filter']);
    user_role_grant_permissions('anonymous', ['access content']);
    // The module is not enabled (its dependencies are heavy): load its class.
    // The test module declares its route.
    $this->container->get('class_loader')
      ->addPsr4('Drupal\\vactory_decoupled\\', dirname(__DIR__, 3) . '/src');
    $this->container->get('router.builder')->rebuild();

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    // Node 1: the target of the link of the test module.
    Node::create(['type' => 'page', 'title' => 'Test page', 'status' => 1])->save();
    PathAlias::create(['path' => '/node/1', 'alias' => '/old-alias', 'langcode' => 'en'])->save();
  }

  /**
   * The URL of the link follows its alias, changed without the page.
   */
  public function testAliasChangedAloneRefreshesTheMenu(): void {
    $this->assertSame(['MISS', '/old-alias'], $this->requestMenu());
    $this->assertSame(['HIT', '/old-alias'], $this->requestMenu());

    $aliases = $this->container->get('entity_type.manager')->getStorage('path_alias')
      ->loadByProperties(['alias' => '/old-alias']);
    reset($aliases)->setAlias('/new-alias')->save();

    $this->assertSame(['MISS', '/new-alias'], $this->requestMenu());
    $this->assertSame(['HIT', '/new-alias'], $this->requestMenu());
  }

  /**
   * Sends GET /_menus as the front does.
   *
   * @return array
   *   The dynamic page cache header and the URL of the link.
   */
  protected function requestMenu(): array {
    $request = Request::create('/_menus', 'GET', [
      'menu_name' => 'menus-alias-test',
      '_format' => 'json',
    ]);
    $response = $this->container->get('http_kernel')->handle($request);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $items = json_decode((string) $response->getContent(), TRUE)['items'];
    return [
      (string) $response->headers->get('X-Drupal-Dynamic-Cache'),
      $items[0]['url'] ?? NULL,
    ];
  }

}
