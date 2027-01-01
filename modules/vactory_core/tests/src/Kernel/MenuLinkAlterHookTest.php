<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\Core\Menu\MenuTreeParameters;
use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\system\Entity\Menu;
use Drupal\vactory_core_menu_link_test\MenuPlaceholder;
use Drupal\Tests\user\Traits\UserCreationTrait;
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
  use UserCreationTrait;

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

  /**
   * A change per account, declared by the hook, is not served to another.
   *
   * The menu is cached with the element that shows it (Redmine #71389). The
   * hook receives the cacheability of the link: the test module adds the
   * user cache context when it puts the name of the account in a link. Both
   * users have the same roles and permissions: only that context tells their
   * menus apart (Redmine #73649).
   */
  public function testHookCacheabilityVariesTheCachedMenu(): void {
    $this->addLink('Account link', 'internal:/', ['weight' => 0]);
    // User 1 bypasses the access checks: not one of the users of the test.
    $this->createUser();
    $first = $this->createUser([], 'first_account');
    $second = $this->createUser([], 'second_account');

    $this->assertStringContainsString('[Account link: first_account]', $this->renderCachedMenuAs($first));
    $html = $this->renderCachedMenuAs($second);
    $this->assertStringContainsString('[Account link: second_account]', $html);
    $this->assertStringNotContainsString('first_account', $html);
    // Each account gets its own variant back from the cache.
    $this->assertStringContainsString('[Account link: first_account]', $this->renderCachedMenuAs($first));
    $this->assertStringContainsString('[Account link: second_account]', $this->renderCachedMenuAs($second));
  }

  /**
   * Renders the menu in a template, with the render cache, as the given user.
   *
   * As a block or a template of a theme that calls simplify_menu(): the
   * cacheability of the menu bubbles to the cached element.
   */
  protected function renderCachedMenuAs(AccountInterface $account): string {
    $this->setCurrentUser($account);
    $build = [
      '#type' => 'inline_template',
      '#template' => "{% for item in simplify_menu('" . static::MENU . "').menu_tree %}[{{ item.text }}]{% endfor %}",
      '#cache' => ['keys' => ['vactory_core_menu_link_test', 'cached_menu']],
    ];
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * An implementation with the three parameters of 3.4.0 is still called.
   *
   * The implementations are called in the order ModuleHandler::alter() uses
   * for the same hook: the cacheability parameter did not change which
   * implementations run, nor their order (Redmine #73649).
   */
  public function testImplementationsOrderAndThreeParameterImplementation(): void {
    $this->installWithDependencies(['vactory_core_menu_link_legacy_test']);
    $this->addLink('Parent', 'internal:/', ['weight' => 0]);

    $tree = $this->menuTree();
    $this->assertSame([
      'vactory_core_menu_link_legacy_test',
      'vactory_core_menu_link_test',
    ], $tree[0]['test_order'] ?? NULL);
    $this->assertSame($this->alterOrder(), $tree[0]['test_order']);
  }

  /**
   * Returns the order in which ModuleHandler::alter() calls the hook.
   */
  protected function alterOrder(): array {
    $tree = $this->container->get('menu.link_tree');
    $elements = $tree->load(static::MENU, new MenuTreeParameters());
    $link = ['text' => ''];
    $entity = NULL;
    $item = reset($elements);
    $this->container->get('module_handler')->alter('vactory_menu_link', $link, $entity, $item);
    return $link['test_order'];
  }

  /**
   * Two menus rendered at the same time, in placeholders, stay apart.
   *
   * A menu that varies per user is rendered in a placeholder; the core
   * renders the placeholders in fibers, which suspend while a menu is built
   * (loading of the link entities, path aliases) and resume in turns. The
   * state of a build was kept in the shared simplify_menu.menu_items
   * service: a build ended with the cacheability of the other one, or with
   * none ("bubbleTreeCacheability(): Argument #1 must be of type
   * CacheableMetadata, null given"). Each build now has its own state
   * (Redmine #73649).
   */
  public function testInterleavedPlaceholderBuilds(): void {
    $this->installWithDependencies(['path_alias']);
    $this->installEntitySchema('path_alias');
    Menu::create(['id' => 'vactory-core-alter-second', 'label' => 'Second'])->save();
    $this->addLink('Account link', 'internal:/account', ['weight' => 0]);
    $this->addLink('First menu', 'internal:/first-menu');
    $this->addLink('Second menu', 'internal:/second-menu', [
      'menu_name' => 'vactory-core-alter-second',
      'weight' => 0,
    ]);
    $this->addLink('Other link', 'internal:/other-link', ['menu_name' => 'vactory-core-alter-second']);
    $this->createUser();
    $this->setCurrentUser($this->createUser([], 'placeholder_account'));

    $lazy = fn (string $menu, string $label) => [
      '#lazy_builder' => [MenuPlaceholder::class . '::build', [$menu, $label]],
      '#create_placeholder' => TRUE,
    ];
    $build = [
      'first' => $lazy(static::MENU, 'first'),
      'second' => $lazy('vactory-core-alter-second', 'second'),
    ];
    $html = (string) $this->container->get('renderer')->renderRoot($build);

    $this->assertMatchesRegularExpression('#<first>(.*)</first>#', $html);
    $this->assertMatchesRegularExpression('#<second>(.*)</second>#', $html);
    preg_match('#<first>(.*)</first>#', $html, $first);
    preg_match('#<second>(.*)</second>#', $html, $second);
    foreach (['[Account link: placeholder_account]', '[First menu]', '[Static link]'] as $text) {
      $this->assertStringContainsString($text, $first[1]);
    }
    $this->assertSame('[Second menu][Other link]', $second[1]);
  }

}
