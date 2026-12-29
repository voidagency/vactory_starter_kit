<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\system\Entity\Menu;
use Drupal\Tests\vactory_decoupled\Traits\MenusEndpointTrait;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * The /_menus endpoint is cached, and a saved link is seen (Redmine #72868).
 *
 * The content of the answer is pinned by MenusEndpointTest and
 * MenusEndpointRealMenuTest, unchanged by the cache.
 *
 * @group vactory_decoupled
 */
class MenusEndpointCacheTest extends ExistingSiteBase {

  use MenusEndpointTrait;

  /**
   * Machine name of the test menu.
   */
  protected string $menuId;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->menuId = 'test-cache-' . strtolower($this->randomMachineName(6));
    $menu = Menu::create(['id' => $this->menuId, 'label' => 'Menu cache test']);
    $menu->save();
    $this->markEntityForCleanup($menu);
  }

  /**
   * Served by the page cache; a link saved or added is in the next answer.
   */
  public function testAnswerIsCachedAndRefreshed(): void {
    $link = MenuLinkContent::create([
      'title' => 'First title',
      'link' => ['uri' => 'internal:/node'],
      'menu_name' => $this->menuId,
    ]);
    $link->save();
    $this->markEntityForCleanup($link);

    $this->assertSame(['First title'], array_column($this->requestMenu($this->menuId)['items'], 'title'));
    $this->requestMenu($this->menuId);
    $this->assertSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'), 'Served by the page cache.');

    $link->set('title', 'Second title')->save();
    $this->assertSame(['Second title'], array_column($this->requestMenu($this->menuId)['items'], 'title'));

    $added = MenuLinkContent::create([
      'title' => 'Added link',
      'link' => ['uri' => 'internal:/node'],
      'menu_name' => $this->menuId,
      'weight' => 5,
    ]);
    $added->save();
    $this->markEntityForCleanup($added);
    $this->assertSame(['Second title', 'Added link'], array_column($this->requestMenu($this->menuId)['items'], 'title'));

    // A child link: the whole tree has it, the first level does not. The
    // answer without depth is cached first, then each depth gets its own.
    $child = MenuLinkContent::create([
      'title' => 'Child link',
      'link' => ['uri' => 'internal:/node'],
      'menu_name' => $this->menuId,
      'parent' => $link->getPluginId(),
    ]);
    $child->save();
    $this->markEntityForCleanup($child);
    $this->assertSame(['Child link'], array_column($this->requestMenu($this->menuId)['items'][0]['below'] ?? [], 'title'));
    $this->requestMenu($this->menuId);
    $this->assertSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'));
    $first_level = $this->requestMenu($this->menuId, ['max_depth' => 1])['items'];
    $this->assertSame(['Second title', 'Added link'], array_column($first_level, 'title'));
    $this->assertEmpty($first_level[0]['below'] ?? [], 'No child link at the first level.');
  }

  /**
   * A menu name without a menu answers an empty list, like an empty menu.
   *
   * @dataProvider unknownMenuNames
   */
  public function testUnknownMenuAnswersEmptyList(string $menu_name): void {
    $this->assertSame([], $this->requestMenu($menu_name)['items']);
  }

  /**
   * Menu names without a menu.
   */
  public static function unknownMenuNames(): array {
    return [
      'machine name' => ['unknown-menu-name'],
      'long name' => [str_repeat('x', 2000)],
      'not ascii' => ["menu-\u{e9}t\u{e9}"],
      'special characters' => ["a'b\"<c>;/ x"],
    ];
  }

  /**
   * A menu name without a menu is not cached: no cache entry per name.
   *
   * A menu that exists is cached, empty or not.
   */
  public function testUnknownMenuIsNotCached(): void {
    $menu_name = 'unknown-' . strtolower($this->randomMachineName(8));
    $this->requestMenu($menu_name);
    $this->assertStringStartsWith('UNCACHEABLE', (string) $this->getSession()->getResponseHeader('X-Drupal-Dynamic-Cache'));
    $this->requestMenu($menu_name);
    $this->assertNotSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'), 'Not served by the page cache.');

    $this->requestMenu($this->menuId);
    $this->requestMenu($this->menuId);
    $this->assertSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'), 'An empty menu is cached.');
  }

}
