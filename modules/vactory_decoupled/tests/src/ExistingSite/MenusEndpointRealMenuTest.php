<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\Core\Site\Settings;
use Drupal\Core\Url;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\node\NodeInterface;
use Drupal\system\Entity\Menu;
use Drupal\Tests\vactory_decoupled\Traits\MenusEndpointTrait;
use Drupal\vactory_decoupled\Controller\MenusController;
use Symfony\Component\HttpFoundation\Request;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests /_menus on real menus: content links, static links, homepage alias.
 *
 * No mocks: the menus hold menu_link_content links to real nodes, external
 * and special links, three levels of children, next to the static links the
 * core declares in the "account" menu (Redmine #72268).
 *
 * @group vactory_decoupled
 */
class MenusEndpointRealMenuTest extends ExistingSiteBase {

  use MenusEndpointTrait;

  /**
   * Front page path set before the test.
   *
   * @var string|null
   */
  protected ?string $originalFrontPage = NULL;

  /**
   * Settings before the test.
   *
   * @var array|null
   */
  protected ?array $originalSettings = NULL;

  /**
   * Links of the "account" menu, keyed by a short name.
   *
   * @var \Drupal\menu_link_content\Entity\MenuLinkContent[]
   */
  protected array $links = [];

  /**
   * Pages the links point to, keyed by a short name.
   *
   * @var \Drupal\node\NodeInterface[]
   */
  protected array $pages = [];

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if ($this->originalSettings !== NULL) {
      new Settings($this->originalSettings);
    }
    if ($this->originalFrontPage !== NULL) {
      \Drupal::configFactory()->getEditable('system.site')
        ->set('page.front', $this->originalFrontPage)
        ->save();
    }
    parent::tearDown();
  }

  /**
   * Adds a menu_link_content link.
   *
   * @param string $menu_name
   *   Machine name of the menu.
   * @param string $title
   *   Title of the link.
   * @param string $uri
   *   URI of the link.
   * @param array $values
   *   Other values of the link.
   */
  protected function addLink(string $menu_name, string $title, string $uri, array $values = []): MenuLinkContent {
    $link = MenuLinkContent::create($values + [
      'title' => $title,
      'link' => ['uri' => $uri],
      'menu_name' => $menu_name,
      'weight' => 0,
    ]);
    $link->save();
    $this->markEntityForCleanup($link);
    return $link;
  }

  /**
   * Adds a child link.
   */
  protected function addChild(MenuLinkContent $parent, string $title, string $uri, array $values = []): MenuLinkContent {
    return $this->addLink($parent->getMenuName(), $title, $uri, $values + [
      'parent' => $parent->getPluginId(),
    ]);
  }

  /**
   * Fills the core "account" menu with content links.
   *
   * The menu keeps its static links: user.page (MenuLinkDefault, logged-in
   * users only) and user.logout (LoginLogoutMenuLink).
   */
  protected function fillAccountMenu(): void {
    $this->pages['news'] = $this->createPage(TRUE);
    $this->pages['article'] = $this->createPage(TRUE);
    $this->pages['draft'] = $this->createPage(FALSE);
    $news = 'entity:node/' . $this->pages['news']->id();
    $article = 'entity:node/' . $this->pages['article']->id();

    // A content link under a static link.
    $this->links['requests'] = $this->addLink('account', 'My requests', $news, [
      'parent' => 'user.page',
    ]);

    // A section without a page, three levels of children under it.
    $section = $this->links['section'] = $this->addLink('account', 'Section', 'route:<nolink>', [
      'weight' => 20,
      'expanded' => 1,
    ]);
    $this->links['news'] = $this->addChild($section, 'News', $news);
    $this->links['article'] = $this->addChild($this->links['news'], 'Article', $article);
    $this->links['doc'] = $this->addChild($this->links['article'], 'Documentation', 'https://www.example.com/doc', [
      'link' => [
        'uri' => 'https://www.example.com/doc',
        'options' => ['attributes' => ['target' => '_blank']],
      ],
    ]);
    $this->links['home'] = $this->addChild($section, 'Home', 'route:<front>', ['weight' => 1]);
    $this->links['decoupled'] = $this->addChild($section, 'Decoupled', $article, [
      'weight' => 2,
      'decoupled_link' => ['uri' => 'internal:/decoupled-target'],
    ]);
    // Hidden by the field of vactory_decoupled: its children go with it.
    $this->links['hidden'] = $this->addChild($section, 'Hidden', $news, [
      'weight' => 3,
      'hide_menu_item' => 1,
    ]);
    $this->addChild($this->links['hidden'], 'Child of hidden', $article);
    // Removed by the access check or by the menu tree itself.
    $this->addChild($section, 'Draft', 'entity:node/' . $this->pages['draft']->id(), ['weight' => 4]);
    $this->addChild($section, 'Disabled', $news, ['weight' => 5, 'enabled' => 0]);
  }

  /**
   * Builds an expected item of the endpoint.
   */
  protected function item(string $id, string $title, string $url, array $below = [], array $options = []): array {
    $item = [
      'id' => $id,
      'title' => $title,
      'options' => $options,
      'url' => $url,
    ];
    if ($below) {
      $item['below'] = $below;
    }
    return $item;
  }

  /**
   * Builds the expected item of a content link.
   */
  protected function linkItem(string $key, string $url, array $below = [], array $options = []): array {
    $link = $this->links[$key];
    return $this->item($link->uuid(), $link->getTitle(), $url, $below, $options);
  }

  /**
   * URL of a page, as the endpoint generates it.
   */
  protected function pageUrl(string $key): string {
    return $this->pages[$key]->toUrl()->toString();
  }

  /**
   * The "Section" item, the same for every visitor.
   */
  protected function expectedSection(): array {
    return $this->linkItem('section', '', [
      $this->linkItem('news', $this->pageUrl('news'), [
        $this->linkItem('article', $this->pageUrl('article'), [
          $this->linkItem('doc', 'https://www.example.com/doc', [], [
            'attributes' => ['target' => '_blank'],
            'external' => TRUE,
          ]),
        ]),
      ]),
      $this->linkItem('home', Url::fromRoute('<front>')->toString()),
      $this->linkItem('decoupled', Url::fromUri('internal:/decoupled-target')->toString()),
    ]);
  }

  /**
   * An anonymous visitor gets the whole menu, static links included.
   *
   * Before Redmine #72268 the endpoint answered 500 on the static links.
   */
  public function testAccountMenuForAnonymous(): void {
    $this->fillAccountMenu();

    $items = $this->requestMenu('account')['items'];

    // The user.page link and its content child need a logged-in user.
    $this->assertSame([
      $this->item('user.logout', 'Log in', Url::fromRoute('user.login')->toString()),
      $this->expectedSection(),
    ], $items);
  }

  /**
   * A logged-in user gets the static links and the content under them.
   */
  public function testAccountMenuForUser(): void {
    $this->fillAccountMenu();
    $this->loginAs($this->createUser(['access content']));

    $items = $this->requestMenu('account')['items'];

    // The logout URL carries a CSRF token of the session: compare the path.
    $this->assertSame('user.logout', $items[1]['id']);
    $logout_url = $items[1]['url'];
    $this->assertSame(
      parse_url(Url::fromRoute('user.logout')->toString(), PHP_URL_PATH),
      parse_url($logout_url, PHP_URL_PATH)
    );
    $this->assertStringContainsString('token=', $logout_url);

    $this->assertSame([
      $this->item('user.page', 'My account', Url::fromRoute('user.page')->toString(), [
        $this->linkItem('requests', $this->pageUrl('news')),
      ]),
      $this->item('user.logout', 'Log out', $logout_url),
      $this->expectedSection(),
    ], $items);
  }

  /**
   * Collects the ids of the items, children included.
   */
  protected function itemIds(array $items): array {
    $ids = [];
    foreach ($items as $item) {
      $ids[] = $item['id'];
      $ids = array_merge($ids, $this->itemIds($item['below'] ?? []));
    }
    return $ids;
  }

  /**
   * A static link with a derivative is sent with its whole plugin id.
   *
   * The "admin" menu holds static links built by derivers (plugin id
   * "base:derivative"). The id of an item is the uuid of a menu_link_content
   * link, or the whole id of a static link: the derivative alone could be
   * the same for two links of different bases.
   */
  public function testDerivedStaticLinkId(): void {
    $this->loginAs($this->createUser([], NULL, TRUE));

    $ids = $this->itemIds($this->requestMenu('admin')['items']);

    $link_manager = \Drupal::service('plugin.manager.menu.link');
    $derived = array_filter($ids, fn(string $id) => str_contains($id, ':'));
    $this->assertNotEmpty($derived, 'The admin menu has static links with a derivative.');
    foreach ($ids as $id) {
      $this->assertTrue($link_manager->hasDefinition($id) || $link_manager->hasDefinition('menu_link_content:' . $id), "Unknown menu link id: $id");
    }
  }

  /**
   * Calls the controller of /_menus in the test process.
   *
   * MENU_USE_HP_ALIAS is read from the settings of the process that answers:
   * a request over HTTP cannot change it. The controller is the one of the
   * route, built by the container, on the real menu tree.
   */
  protected function callController(string $menu_name, bool $use_homepage_alias): array {
    $this->originalSettings ??= Settings::getAll();
    new Settings(['MENU_USE_HP_ALIAS' => $use_homepage_alias] + $this->originalSettings);
    $controller = \Drupal::classResolver()->getInstanceFromDefinition(MenusController::class);
    $request = Request::create('/_menus', 'GET', ['menu_name' => $menu_name]);
    $response = $controller->index($request);
    $this->assertSame(200, $response->getStatusCode());
    return json_decode($response->getContent(), TRUE)['items'];
  }

  /**
   * Creates the homepage: a page with an alias, set as the front page.
   */
  protected function createHomepage(): NodeInterface {
    $alias = '/home-' . strtolower($this->randomMachineName(8));
    $homepage = $this->createPage(TRUE, [
      'path' => ['alias' => $alias, 'pathauto' => 0],
    ]);
    $this->assertSame($alias, \Drupal::service('path_alias.manager')->getAliasByPath('/node/' . $homepage->id()));

    $config = \Drupal::configFactory()->getEditable('system.site');
    $this->originalFrontPage = $config->get('page.front');
    $config->set('page.front', '/node/' . $homepage->id())->save();
    return $homepage;
  }

  /**
   * With MENU_USE_HP_ALIAS, the links to the homepage get its alias.
   */
  public function testHomepageAlias(): void {
    $homepage = $this->createHomepage();
    $alias = $homepage->path->alias;
    $other = $this->createPage(TRUE);

    $menu_name = 'test-hp-' . strtolower($this->randomMachineName(6));
    $menu = Menu::create(['id' => $menu_name, 'label' => 'Homepage alias test']);
    $menu->save();
    $this->markEntityForCleanup($menu);
    $home = $this->addLink($menu_name, 'Home', 'entity:node/' . $homepage->id());
    $page = $this->addLink($menu_name, 'Other page', 'entity:node/' . $other->id(), ['weight' => 1]);
    $home_child = $this->addLink($menu_name, 'Home again', 'entity:node/' . $homepage->id(), [
      'parent' => $page->getPluginId(),
    ]);
    $front = Url::fromRoute('<front>')->toString();
    $other_url = $other->toUrl()->toString();

    // Without the setting, a link to the homepage is sent as the front page.
    $expected = [
      $this->item($home->uuid(), 'Home', $front),
      $this->item($page->uuid(), 'Other page', $other_url, [
        $this->item($home_child->uuid(), 'Home again', $front),
      ]),
    ];
    $this->assertSame($expected, $this->callController($menu_name, FALSE));

    // With the setting, the alias of the homepage is added, at every level.
    $expected[0]['url'] = $front . $alias;
    $expected[1]['below'][0]['url'] = $front . $alias;
    $this->assertSame($expected, $this->callController($menu_name, TRUE));
  }

}
