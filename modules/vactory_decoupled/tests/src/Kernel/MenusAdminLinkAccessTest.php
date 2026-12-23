<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * A link to an administration overview follows the access rule of core.
 *
 * /admin/config (system.admin_config) is an overview page: since Drupal 10.2
 * core gives access to it only to an account that can open one of the pages
 * it lists (SystemAdminMenuBlockAccessCheck), "access administration pages"
 * is not enough. The menus endpoint checks the access of each link like a
 * menu of Drupal does: such a link is absent for an account that only has
 * "access administration pages" and "bypass node access" (Redmine #71448,
 * expected), and present with a permission of a listed page. The request goes
 * through the HTTP kernel, to the controller of /_menus.
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class MenusAdminLinkAccessTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'path_alias',
    'vactory_decoupled_menu_api_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('path_alias');
    $this->installConfig(['system', 'user']);
    // The module is not enabled (its dependencies are heavy): load its class.
    $this->container->get('class_loader')
      ->addPsr4('Drupal\\vactory_decoupled\\', dirname(__DIR__, 3) . '/src');
    $this->container->get('router.builder')->rebuild();
    $this->container->get('plugin.manager.menu.link')->rebuild();
    // Uid 1 would have every permission.
    $this->createUser();
  }

  /**
   * Titles of the test menu for an account with these permissions.
   */
  protected function titlesFor(array $permissions): array {
    $this->setCurrentUser($this->createUser($permissions));
    $request = Request::create('/_menus', 'GET', [
      'menu_name' => 'menu-api-test',
      '_format' => 'json',
    ]);
    $response = $this->container->get('http_kernel')->handle($request);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    return array_column(json_decode($response->getContent(), TRUE)['items'], 'title');
  }

  /**
   * Without access to a page of /admin/config, its link is absent.
   */
  public function testOverviewLinkNeedsListedPage(): void {
    $this->assertSame(['Front page link'], $this->titlesFor([
      'access content',
      'access administration pages',
      'bypass node access',
    ]));
  }

  /**
   * With access to a page listed by /admin/config, its link is sent.
   */
  public function testOverviewLinkWithListedPage(): void {
    $this->assertSame(['Configuration link', 'Front page link'], $this->titlesFor([
      'access content',
      'access administration pages',
      'administer site configuration',
    ]));
  }

}
