<?php

namespace Drupal\vactory_core;

use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Menu\MenuLinkTreeElement;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\menu_link_content\MenuLinkContentInterface;
use Drupal\simplify_menu\MenuItems as MenuItemsBase;
use Drupal\menu_link_content\Plugin\Menu\MenuLinkContent as MenuLinkContentPlugin;

/**
 * Simplify Menu items, extended with role access and language filtering.
 *
 * @package \Drupal\simplify_menu
 */
class MenuItems extends MenuItemsBase {

  /**
   * Menu drupal id.
   *
   * @var string
   */
  protected $menuId;

  /**
   * Menu drupal field definitions.
   *
   * @var array
   */
  protected $menuFields;

  /**
   * Entity repository interface.
   *
   * @var \Drupal\Core\Entity\EntityRepositoryInterface
   */
  protected $entityRepository;

  /**
   * Entity field manager interface.
   *
   * @var \Drupal\Core\Entity\EntityFieldManagerInterface
   */
  protected $entityFieldManager;

  /**
   * Entity type manager interface.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * Account proxy service.
   *
   * @var \Drupal\Core\Session\AccountProxyInterface
   */
  protected $currentUser;

  /**
   * Module handler, to invoke hook_vactory_menu_link_alter().
   *
   * Not typed: a class of a project that extends this one may already declare
   * the property.
   *
   * @var \Drupal\Core\Extension\ModuleHandlerInterface|null
   */
  protected $moduleHandler;

  /**
   * Renderer, to bubble the cacheability of the tree (Redmine #71389).
   *
   * Not typed, for the same reason as $moduleHandler.
   *
   * @var \Drupal\Core\Render\RendererInterface|null
   */
  protected $renderer;

  /**
   * Cacheability of the tree being built by getMenuTree().
   *
   * Only set on the copy of the service that builds a tree, never on the
   * shared service (Redmine #73649). Not typed, for the same reason as
   * $moduleHandler.
   *
   * @var \Drupal\Core\Cache\CacheableMetadata|null
   */
  protected $treeCacheability;

  /**
   * Injects our dependencies.
   *
   * Setter injection (see VactoryCoreServiceProvider): the parent constructor
   * arguments are left untouched, so simplify_menu can change them without
   * breaking the container.
   */
  public function setVactoryServices(
    EntityRepositoryInterface $entityRepository,
    EntityFieldManagerInterface $entityFieldManager,
    EntityTypeManagerInterface $entityTypeManager,
    AccountProxyInterface $currentUser,
  ): void {
    $this->entityRepository = $entityRepository;
    $this->entityFieldManager = $entityFieldManager;
    $this->entityTypeManager = $entityTypeManager;
    $this->currentUser = $currentUser;
  }

  /**
   * Injects the module handler (see VactoryCoreServiceProvider).
   *
   * A setter of its own: setVactoryServices() keeps its signature, so a class
   * of a project that overrides it still loads.
   */
  public function setModuleHandler(ModuleHandlerInterface $moduleHandler): void {
    $this->moduleHandler = $moduleHandler;
  }

  /**
   * Injects the renderer (see VactoryCoreServiceProvider).
   */
  public function setRenderer(RendererInterface $renderer): void {
    $this->renderer = $renderer;
  }

  /**
   * Map menu tree into an array.
   *
   * @param array $links
   *   The array of menu tree links.
   * @param string $submenuKey
   *   The key for the submenu to simplify.
   *
   * @return array
   *   The simplified menu tree array.
   */
  protected function simplifyLinks(array $links, string $submenuKey = 'submenu'): array {
    $result = [];
    $current_user_roles = $this->currentUser->getRoles();
    foreach ($links as $item) {
      $this->addTreeCacheability($item->link);
      // The result of a link that is not shown counts too: the link shows
      // for another user, or once its target is published.
      $this->addTreeCacheability($item->access);
      if (!$this->isLinkShown($item)) {
        continue;
      }

      $entity = $this->loadLinkEntity($item);
      if ($entity && !self::checkMenuRole($entity, $current_user_roles)) {
        continue;
      }

      $simplifiedLink = $this->buildSimplifiedLink($item, $entity);
      if ($item->hasChildren) {
        $simplifiedLink[$submenuKey] = $this->simplifyLinks($item->subtree);
      }
      $this->alterLink($simplifiedLink, $entity, $item);
      $result[] = $simplifiedLink;
    }

    return $result;
  }

  /**
   * Whether a link of the tree is shown.
   *
   * Same checks as simplify_menu 3.3 and MenuLinkTree::build(): the
   * checkAccess manipulator does not remove inaccessible links, the code
   * using the tree has to skip them.
   */
  private function isLinkShown(MenuLinkTreeElement $item): bool {
    if (!$item->link->isEnabled()) {
      return FALSE;
    }
    return !($item->access instanceof AccessResultInterface && !$item->access->isAllowed());
  }

  /**
   * Returns the menu_link_content entity of a link, in the current language.
   *
   * @return \Drupal\menu_link_content\Entity\MenuLinkContent|null
   *   The entity, NULL for a link that is not a menu_link_content.
   */
  private function loadLinkEntity(MenuLinkTreeElement $item) {
    $menu_plugin_id = $item->link->getPluginId();
    if (strpos($menu_plugin_id, 'menu_link_content') !== 0) {
      return NULL;
    }
    // Pull the path from the menu link content.
    if ($item->link instanceof MenuLinkContentPlugin) {
      $entity = $item->link->getEntity();
    }
    else {
      [, $uuid] = explode(':', $menu_plugin_id, 2);
      $entity = $this->entityRepository->loadEntityByUuid('menu_link_content', $uuid);
    }
    $entity = $this->entityRepository->getTranslationFromContext($entity);
    $this->addLinkEntityCacheability($entity);
    return $entity;
  }

  /**
   * Builds the simplified link, without its submenu.
   *
   * @param \Drupal\Core\Menu\MenuLinkTreeElement $item
   *   The element of the menu tree.
   * @param \Drupal\menu_link_content\Entity\MenuLinkContent|null $entity
   *   The entity of the link, NULL for a static link.
   */
  private function buildSimplifiedLink(MenuLinkTreeElement $item, $entity): array {
    $simplifiedLink = [
      'text'         => (isset($entity) && !empty($entity->get('title'))) ? $entity->get('title')->first()->getValue()['value'] : $item->link->getTitle(),
      'url'          => (isset($entity) && !empty($entity->getUrlObject()
        ->toString())) ? $entity->getUrlObject()
        ->toString() : $item->link->getUrlObject()->toString(),
      'options'      => [],
      'fields'       => [],
      'active_trail' => FALSE,
      'active'       => FALSE,
    ];

    if ($options = $item->link->getUrlObject()->getOptions()) {
      $simplifiedLink['options'] = $options;
    }

    // Add fields to simplified module.
    if ($entity) {
      $simplifiedLink['fields'] = $entity->getFields();
    }

    // Like simplify_menu: lets modules add items to the link, at the same
    // point of the build (Redmine #72192).
    $this->moduleHandler?->alter('simplify_menu_simplified_link', $simplifiedLink, $item->link);

    if ($this->isCurrentPath($simplifiedLink['url'])) {
      $simplifiedLink['active'] = TRUE;
    }

    $plugin_id = $item->link->getPluginId();
    if (isset($this->activeMenuTree[$plugin_id]) && $this->activeMenuTree[$plugin_id] == TRUE) {
      $simplifiedLink['active_trail'] = TRUE;
    }
    return $simplifiedLink;
  }

  /**
   * Lets modules alter a link kept in the simplified tree.
   *
   * Only called for the links the current user gets: disabled, inaccessible
   * and role-restricted links are skipped before.
   *
   * @param array $link
   *   The simplified link, its submenu included.
   * @param \Drupal\menu_link_content\MenuLinkContentInterface|null $entity
   *   The menu link content entity, in the current language, or NULL for a
   *   link that is not a menu_link_content (links.menu.yml of a module).
   * @param \Drupal\Core\Menu\MenuLinkTreeElement $item
   *   The element of the menu tree.
   *
   * @see hook_vactory_menu_link_alter()
   */
  protected function alterLink(array &$link, ?MenuLinkContentInterface $entity, MenuLinkTreeElement $item): void {
    if (!$this->moduleHandler) {
      return;
    }
    // ModuleHandler::alter() passes three arguments at most: the
    // implementations are called directly, with the cacheability of the link
    // as fourth argument. An implementation that declares three parameters
    // is called as before (Redmine #73649).
    $cacheability = new CacheableMetadata();
    $this->moduleHandler->invokeAllWith(
      'vactory_menu_link_alter',
      function (callable $hook) use (&$link, $entity, $item, $cacheability): void {
        $hook($link, $entity, $item, $cacheability);
      }
    );
    $this->addTreeCacheability($cacheability);
  }

  /**
   * Get header menu links.
   *
   * @param string $menuId
   *   Menu drupal id.
   *
   * @return array
   *   Render array of menu items.
   */
  public function getMenuTree(string $menuId = 'main'): array {
    // The service is shared, and two menus can be built at the same time:
    // placeholders are rendered in fibers, which suspend in the middle of a
    // build (entity or path alias loading), and a hook can build another
    // menu. Each build works on its own copy of the service: the state of a
    // build (cacheability, active trail, menu) never leaks into another one
    // (Redmine #73649).
    $build = clone $this;
    return $build->buildMenuTree($menuId);
  }

  /**
   * Builds the simplified tree of a menu, on a copy of the service.
   *
   * @param string $menuId
   *   Menu drupal id.
   *
   * @return array
   *   Render array of menu items.
   *
   * @see ::getMenuTree()
   */
  protected function buildMenuTree(string $menuId): array {
    $this->menuId = $menuId;
    $this->menuFields = $this->entityFieldManager->getFieldDefinitions('menu_link_content', $menuId);

    // A saved link invalidates the tag of its menu; the active link and the
    // active trail follow the page; the links are filtered by the language
    // of the content (menu_manipulator). The menu reads no query parameter,
    // and the active link is compared on the path only: no variant per query
    // string (tracking parameters such as utm_* or fbclid).
    $cacheability = (new CacheableMetadata())
      ->addCacheTags(['config:system.menu.' . $menuId])
      ->addCacheContexts([
        'route.menu_active_trails:' . $menuId,
        'url.path',
        'languages:language_content',
      ]);
    $this->treeCacheability = $cacheability;
    $tree = parent::getMenuTree($menuId);
    $this->bubbleTreeCacheability($cacheability);
    return $tree;
  }

  /**
   * Whether a link URL is the path of the current request.
   *
   * Compared on the path only, query string and fragment left out on both
   * sides: the menu is cached per path (url.path), not per query string
   * (Redmine #71389).
   *
   * @param mixed $url
   *   The URL of the simplified link.
   */
  protected function isCurrentPath($url): bool {
    if (!is_string($url) || $url === '') {
      return FALSE;
    }
    $request_uri = \Drupal::request()->getRequestUri();
    $request_path = substr($request_uri, 0, strcspn($request_uri, '?#'));
    return $request_path === substr($url, 0, strcspn($url, '?#'));
  }

  /**
   * Adds the cacheability of an object to the tree being built.
   *
   * @param mixed $object
   *   A menu link, an access result, an entity; anything else is ignored.
   */
  protected function addTreeCacheability($object): void {
    if ($this->treeCacheability && $object instanceof CacheableDependencyInterface) {
      $this->treeCacheability->addCacheableDependency($object);
    }
  }

  /**
   * Adds the cacheability of a menu_link_content entity to the tree.
   *
   * Its roles (menu_role_show_role) are checked against the roles of the
   * user.
   */
  protected function addLinkEntityCacheability(MenuLinkContentInterface $entity): void {
    if (!$this->treeCacheability) {
      return;
    }
    $this->treeCacheability->addCacheableDependency($entity);
    if (!$entity->get('menu_role_show_role')->isEmpty()) {
      $this->treeCacheability->addCacheContexts(['user.roles']);
    }
  }

  /**
   * Bubbles the cacheability of the tree to the element being rendered.
   *
   * The Twig function simplify_menu() returns an array, with no place for
   * cacheability: it is bubbled to the render context, as the URLs generated
   * in a template are. The block or the template that shows the menu is then
   * cached per user when the access to a link varies per user, and is
   * invalidated when the target of a link changes (Redmine #71389).
   * Called from a controller, the cacheability reaches its response through
   * the render context the core sets up. Outside of a render context (a
   * Drush command), nothing is bubbled, as before.
   */
  protected function bubbleTreeCacheability(CacheableMetadata $cacheability): void {
    $renderer = $this->renderer ?? \Drupal::service('renderer');
    if (!$renderer->hasRenderContext()) {
      return;
    }
    $build = [];
    $cacheability->applyTo($build);
    $renderer->render($build);
  }

  /**
   * Check if user have a role access or not.
   *
   * @param \Drupal\menu_link_content\Entity\MenuLinkContent $menu_item
   *   The menu item.
   * @param array $current_user_roles
   *   Current user roles.
   *
   * @return bool
   *   The menu access.
   */
  public function checkMenuRole(MenuLinkContent $menu_item, array $current_user_roles) {
    $menu_show_roles = $menu_item->get('menu_role_show_role')->getValue();
    $validate = TRUE;
    if (!empty($menu_show_roles) && empty(self::searchMultidimensionalArray($current_user_roles, $menu_show_roles))) {
      $validate = FALSE;
    }

    return $validate;
  }

  /**
   * Search array in array Multidimensionaly.
   *
   * @param array $array_data
   *   The array sought.
   * @param array $array_base
   *   The array search in.
   *
   * @return array
   *   The data array.
   */
  protected function searchMultidimensionalArray(array $array_data, array $array_base) {
    $array_base = array_column($array_base, 'target_id');
    $data = [];
    foreach ($array_data as $value) {
      if (in_array($value, $array_base)) {
        $data[] = $value;
      }
    }
    return $data;
  }

}
