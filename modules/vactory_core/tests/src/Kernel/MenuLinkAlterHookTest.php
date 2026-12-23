<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\system\Entity\Menu;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Hook_vactory_menu_link_alter(), called by MenuItems (Redmine #72111).
 *
 * The test module vactory_core_menu_link_test implements the hook: it adds a
 * "test_alter" key to each link and records the links it is called for. The
 * tree is read through the simplify_menu.menu_items service and the Twig
 * function simplify_menu(), as the templates of the profile and the projects
 * do.
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class MenuLinkAlterHookTest extends KernelTestBase {

  use DeclaredDependenciesTrait;

  // phpcs:disable DrupalPractice.Objects.StrictSchemaDisabled.StrictConfigSchema

  /**
   * Off: the config shipped by the profile still fails its schema.
   *
   * Keys without schema remain (Redmine #71770, #1019); this test reads menu
   * trees, not config.
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  // phpcs:enable

  /**
   * Machine name of the test menu (links.menu.yml of the test module).
   */
  protected const MENU = 'vactory-core-alter-test';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpProfileSite();
    // Installed by the profile on every site, but not declared by
    // vactory_core: menu_link_content, and menu_manipulator (patch of the
    // profile on simplify_menu, Redmine #71512).
    $this->installWithDependencies([
      'menu_link_content',
      'menu_manipulator',
      'vactory_core',
      'vactory_core_menu_link_test',
    ]);
    $this->installEntitySchema('menu_link_content');
    Menu::create(['id' => static::MENU, 'label' => 'Alter test'])->save();
    $this->container->get('router.builder')->rebuild();
    $this->container->get('plugin.manager.menu.link')->rebuild();
  }

  /**
   * Adds a link to the test menu.
   */
  protected function addLink(string $title, string $uri, array $values = []): MenuLinkContent {
    $link = MenuLinkContent::create($values + [
      'title' => $title,
      'link' => ['uri' => $uri],
      'menu_name' => static::MENU,
      'expanded' => TRUE,
      'weight' => 10,
    ]);
    $link->save();
    return $link;
  }

  /**
   * Returns the simplified tree of the test menu.
   */
  protected function menuTree(): array {
    return $this->container->get('simplify_menu.menu_items')->getMenuTree(static::MENU)['menu_tree'];
  }

  /**
   * Returns the titles of the links the hook was called for.
   */
  protected function hookCalls(): array {
    return $this->container->get('state')->get('vactory_core_menu_link_test.calls', []);
  }

  /**
   * The key added by the hook is in the tree, at every level.
   */
  public function testHookAltersKeptLinks(): void {
    $parent = $this->addLink('Parent', 'internal:/', ['weight' => 0]);
    $child = $this->addLink('Child', 'internal:/', ['parent' => $parent->getPluginId()]);

    $tree = $this->menuTree();
    $this->assertSame(['Parent', 'Static link'], array_column($tree, 'text'));

    // A menu_link_content: the entity is passed, the submenu is built.
    $this->assertSame([
      'uuid' => $parent->uuid(),
      'plugin_id' => $parent->getPluginId(),
      'submenu' => 1,
    ], $tree[0]['test_alter'] ?? NULL);
    $this->assertSame([
      'uuid' => $child->uuid(),
      'plugin_id' => $child->getPluginId(),
      'submenu' => 0,
    ], $tree[0]['submenu'][0]['test_alter'] ?? NULL);

    // A link of a links.menu.yml: no entity.
    $this->assertSame([
      'uuid' => NULL,
      'plugin_id' => 'vactory_core_menu_link_test.static',
      'submenu' => 0,
    ], $tree[1]['test_alter'] ?? NULL);

    // The keys built by MenuItems are still there.
    $keys = [
      'text',
      'url',
      'options',
      'fields',
      'active',
      'active_trail',
      'submenu',
    ];
    foreach ($keys as $key) {
      $this->assertArrayHasKey($key, $tree[0]);
    }
  }

  /**
   * The hook of simplify_menu is called for each kept link, as upstream.
   *
   * MenuItems of the profile overrides simplifyLinks() of simplify_menu: the
   * hook hook_simplify_menu_simplified_link_alter() was never called
   * (Redmine #72192).
   */
  public function testSimplifyMenuHookCalled(): void {
    $parent = $this->addLink('Parent', 'internal:/', ['weight' => 0]);
    $child = $this->addLink('Child', 'internal:/', ['parent' => $parent->getPluginId()]);

    $tree = $this->menuTree();
    $this->assertSame($parent->getPluginId(), $tree[0]['test_upstream_alter'] ?? NULL);
    $this->assertSame($child->getPluginId(), $tree[0]['submenu'][0]['test_upstream_alter'] ?? NULL);
    $this->assertSame('vactory_core_menu_link_test.static', $tree[1]['test_upstream_alter'] ?? NULL);
  }

  /**
   * The key reaches the templates through the Twig function simplify_menu().
   */
  public function testHookResultInTwigFunction(): void {
    $this->addLink('Parent', 'internal:/', ['weight' => 0]);
    $template = $this->container->get('twig')->createTemplate(
      "{% for item in simplify_menu('" . static::MENU . "').menu_tree %}[{{ item.text }}:{{ item.test_alter.plugin_id }}]{% endfor %}"
    );
    $html = $template->render([]);
    $this->assertStringContainsString('[Parent:menu_link_content:', $html);
    $this->assertStringContainsString('[Static link:vactory_core_menu_link_test.static]', $html);
  }

  /**
   * Removed links stay removed, and the hook is not called for them.
   */
  public function testHookNotCalledForRemovedLinks(): void {
    $this->assertTrue($this->container->get('current_user')->isAnonymous());
    $parent = $this->addLink('Parent', 'internal:/', ['weight' => 0]);
    $this->addLink('Inaccessible child', 'internal:/admin/config', ['parent' => $parent->getPluginId()]);
    $this->addLink('Inaccessible link', 'internal:/admin/config');
    $this->addLink('Disabled link', 'internal:/', ['enabled' => FALSE]);
    $this->addLink('Administrators only', 'internal:/', [
      'menu_role_show_role' => ['administrator'],
    ]);

    $tree = $this->menuTree();
    $this->assertSame(['Parent', 'Static link'], array_column($tree, 'text'));
    $this->assertSame([], $tree[0]['submenu']);
    $this->assertSame(0, $tree[0]['test_alter']['submenu']);

    $calls = $this->hookCalls();
    sort($calls);
    $this->assertSame(['Parent', 'Static link'], $calls);
  }

}
