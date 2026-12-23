<?php

namespace Drupal\Tests\vactory_header\Kernel;

use Drupal\block\Entity\Block;
use Drupal\Core\Menu\MenuTreeParameters;
use Drupal\KernelTests\KernelTestBase;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\system\Entity\Menu;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\Request;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The cached header follows the access to the links of its menu.
 *
 * Redmine #71389: the Twig function simplify_menu() did not bubble the
 * cacheability of the menu (access results of the links, roles, path of the
 * active link). The header block, cached for good, then showed the menu of
 * the first user who displayed it, until the cache was cleared.
 *
 * The test places a header block of the profile and renders it as Drupal
 * does on a page: through the view builder of the block, with the render
 * cache.
 *
 * @group vactory_header
 */
#[RunTestsInSeparateProcesses]
class MenuAccessCacheabilityTest extends KernelTestBase {

  use DeclaredDependenciesTrait;
  use UserCreationTrait;

  // phpcs:disable DrupalPractice.Objects.StrictSchemaDisabled.StrictConfigSchema

  /**
   * Off: the config shipped by the profile still fails its schema.
   *
   * Keys without schema remain (Redmine #71770, #1019); this test reads
   * rendered HTML, not config.
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  // phpcs:enable

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * The placed header block.
   */
  protected Block $block;

  /**
   * Cache contexts of the last rendered header, bubbled ones included.
   *
   * @var string[]
   */
  protected array $lastCacheContexts = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpProfileSite();
    // Installed by the profile on every site, but not declared by
    // vactory_header (Redmine #71512): block_content (vactory_header_install)
    // and menu_manipulator (patch of the profile on simplify_menu).
    $this->installWithDependencies([
      'block_content',
      'menu_manipulator',
      'node',
      'vactory_header',
    ]);
    $this->container->get('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
    if (!Menu::load('main')) {
      Menu::create(['id' => 'main', 'label' => 'Main'])->save();
    }
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->block = Block::create([
      'id' => 'test_header',
      'theme' => 'stark',
      'region' => 'header',
      'plugin' => 'vactory_header_block1',
      'settings' => ['label' => 'Header', 'label_display' => FALSE],
    ]);
    $this->block->save();
    // User 1 bypasses the access checks: not one of the users of the test.
    $this->createUser();
  }

  /**
   * Creates a role with the permissions of a member of the site.
   */
  protected function createMemberRole(string $id): string {
    Role::create(['id' => $id, 'label' => $id])->save();
    user_role_grant_permissions($id, [
      'access content',
      'view own unpublished content',
    ]);
    return $id;
  }

  /**
   * Adds a link to the main menu.
   */
  protected function addLink(string $title, string $uri, array $values = []): MenuLinkContent {
    $link = MenuLinkContent::create($values + [
      'title' => $title,
      'link' => ['uri' => $uri],
      'menu_name' => 'main',
    ]);
    $link->save();
    return $link;
  }

  /**
   * Creates a page owned by a user.
   */
  protected function createPage(UserInterface $owner, bool $published): NodeInterface {
    $node = Node::create([
      'type' => 'page',
      'title' => 'Page',
      'uid' => $owner->id(),
      'status' => $published,
    ]);
    $node->save();
    return $node;
  }

  /**
   * Makes a request for the given path the current request.
   */
  protected function pushRequest(string $path): void {
    $request_stack = $this->container->get('request_stack');
    $request = Request::create($path);
    $request->setSession($request_stack->getCurrentRequest()->getSession());
    $request_stack->push($request);
  }

  /**
   * Renders the header block as the given user, with the render cache.
   *
   * Each render stands for a new request: the access results kept in memory
   * by the access handler of the nodes are cleared.
   */
  protected function renderHeaderAs(UserInterface $account): string {
    $this->setCurrentUser($account);
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();
    $build = $this->container->get('entity_type.manager')
      ->getViewBuilder('block')
      ->view(Block::load($this->block->id()));
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->lastCacheContexts = $build['#cache']['contexts'] ?? [];
    return $html;
  }

  /**
   * The draft of a user does not reach the other users through the cache.
   *
   * Both users have the same permissions: only the access to the node, which
   * varies by user, tells them apart.
   */
  public function testOwnUnpublishedContentIsNotShared(): void {
    $role = $this->createMemberRole('member');
    $author = $this->createUser([], 'author', FALSE, ['roles' => [$role]]);
    $other = $this->createUser([], 'other', FALSE, ['roles' => [$role]]);
    $draft = $this->createPage($author, FALSE);
    $this->addLink('Draft of the author', 'entity:node/' . $draft->id());
    $this->addLink('Public link', 'internal:/public');

    $this->assertStringContainsString('Draft of the author', $this->renderHeaderAs($author));
    $html = $this->renderHeaderAs($other);
    $this->assertStringContainsString('Public link', $html, 'The menu is rendered.');
    $this->assertStringNotContainsString('Draft of the author', $html);
    // The author still gets the variant with the draft.
    $this->assertStringContainsString('Draft of the author', $this->renderHeaderAs($author));
  }

  /**
   * A page published after the header was cached shows in the menu.
   */
  public function testPublishedTargetReachesCachedMenu(): void {
    $role = $this->createMemberRole('member');
    $author = $this->createUser([], 'author', FALSE, ['roles' => [$role]]);
    $visitor = $this->createUser([], 'visitor', FALSE, ['roles' => [$role]]);
    $page = $this->createPage($author, FALSE);
    $this->addLink('Soon published', 'entity:node/' . $page->id());

    $this->assertStringNotContainsString('Soon published', $this->renderHeaderAs($visitor));
    $page->setPublished()->save();
    $this->assertStringContainsString('Soon published', $this->renderHeaderAs($visitor));
    $page->setUnpublished()->save();
    $this->assertStringNotContainsString('Soon published', $this->renderHeaderAs($visitor));
  }

  /**
   * A link restricted to a role does not reach the other roles.
   *
   * Both roles have the same permissions: the permissions hash, a default
   * cache context, does not tell them apart.
   */
  public function testRoleRestrictedLinkIsNotShared(): void {
    $editor_role = $this->createMemberRole('editor_like');
    $member_role = $this->createMemberRole('member');
    $editor = $this->createUser([], 'editor', FALSE, ['roles' => [$editor_role]]);
    $member = $this->createUser([], 'member', FALSE, ['roles' => [$member_role]]);
    $this->addLink('Editors only', 'internal:/editors', [
      'menu_role_show_role' => [['target_id' => $editor_role]],
    ]);
    $this->addLink('Public link', 'internal:/public');

    $this->assertStringContainsString('Editors only', $this->renderHeaderAs($editor));
    $html = $this->renderHeaderAs($member);
    $this->assertStringContainsString('Public link', $html, 'The menu is rendered.');
    $this->assertStringNotContainsString('Editors only', $html);
  }

  /**
   * The access to a link restricted to a role varies by role when allowed.
   *
   * The menus endpoint of vactory_decoupled reads the cacheability of the
   * access results of the tree (Redmine #72868): a link allowed to a role
   * must not reach, through its cache, the roles with the same permissions.
   */
  public function testRoleRestrictionAccessVariesByRole(): void {
    $editor_role = $this->createMemberRole('editor_like');
    $editor = $this->createUser([], 'editor', FALSE, ['roles' => [$editor_role]]);
    $link = $this->addLink('Editors only', 'internal:/editors', [
      'menu_role_show_role' => [['target_id' => $editor_role]],
    ]);
    $this->setCurrentUser($editor);

    $menu_tree = $this->container->get('menu.link_tree');
    $tree = $menu_tree->transform($menu_tree->load('main', new MenuTreeParameters()), [
      ['callable' => 'menu.default_tree_manipulators:checkAccess'],
    ]);
    $access = $tree[$link->getPluginId()]->access;
    $this->assertTrue($access->isAllowed());
    $this->assertContains('user.roles', $access->getCacheContexts());
  }

  /**
   * The active link follows the path of the page.
   */
  public function testActiveLinkFollowsThePath(): void {
    $role = $this->createMemberRole('member');
    $visitor = $this->createUser([], 'visitor', FALSE, ['roles' => [$role]]);
    $this->addLink('First', 'internal:/first');
    $this->addLink('Second', 'internal:/second');

    $this->pushRequest('/first');
    $this->assertMatchesRegularExpression('#<a href="/first"[^>]*class="menu__link is-active#', $this->renderHeaderAs($visitor));
    $this->pushRequest('/second');
    $html = $this->renderHeaderAs($visitor);
    $this->assertMatchesRegularExpression('#<a href="/second"[^>]*class="menu__link is-active#', $html);
    $this->assertDoesNotMatchRegularExpression('#<a href="/first"[^>]*class="menu__link is-active#', $html);
  }

  /**
   * Query parameters (tracking, for instance) neither vary nor break the menu.
   *
   * The menu reads no query parameter: it is cached per path, and the active
   * link is compared on the path, whatever the query string.
   */
  public function testQueryStringIsIgnored(): void {
    $role = $this->createMemberRole('member');
    $visitor = $this->createUser([], 'visitor', FALSE, ['roles' => [$role]]);
    $this->addLink('First', 'internal:/first');
    $this->addLink('Second', 'internal:/second');
    $active_first = '#<a href="/first"[^>]*class="menu__link is-active#';

    $this->pushRequest('/first?utm_source=newsletter');
    $this->assertMatchesRegularExpression($active_first, $this->renderHeaderAs($visitor));
    $this->assertContains('url.path', $this->lastCacheContexts);
    $this->assertEmpty(array_filter($this->lastCacheContexts, fn (string $context) => $context === 'url' || str_starts_with($context, 'url.query_args')), 'The menu does not vary by query string.');

    $this->pushRequest('/first?fbclid=abc');
    $this->assertMatchesRegularExpression($active_first, $this->renderHeaderAs($visitor));
    $this->pushRequest('/first');
    $this->assertMatchesRegularExpression($active_first, $this->renderHeaderAs($visitor));
  }

}
