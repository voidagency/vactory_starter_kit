<?php

namespace Drupal\vactory_core;

use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Menu\MenuLinkTreeElement;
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
      // Same checks as simplify_menu 3.3 and MenuLinkTree::build(): the
      // checkAccess manipulator does not remove inaccessible links, the code
      // using the tree has to skip them.
      if (!$item->link->isEnabled()) {
        continue;
      }
      if ($item->access instanceof AccessResultInterface && !$item->access->isAllowed()) {
        continue;
      }

      $url_object = $item->link->getUrlObject();

      $entity = NULL;
      $menu_plugin_id = $item->link->getPluginId();

      // Pull the path from the menu link content.
      if (strpos($menu_plugin_id, 'menu_link_content') === 0) {
        /** @var \Drupal\menu_link_content\Entity\MenuLinkContent $entity */
        if ($item->link instanceof MenuLinkContentPlugin) {
          $entity = $item->link->getEntity();
        }
        else {
          [, $uuid] = explode(':', $menu_plugin_id, 2);
          $entity = $this->entityRepository->loadEntityByUuid('menu_link_content', $uuid);
        }
        $entity = $this->entityRepository->getTranslationFromContext($entity);
      }

      if ($entity && !self::checkMenuRole($entity, $current_user_roles)) {
        continue;
      }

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

      if ($options = $url_object->getOptions()) {
        $simplifiedLink['options'] = $options;
      }

      // Add fields to simplified module.
      if ($entity) {
        $simplifiedLink['fields'] = $entity->getFields();
      }

      // Like simplify_menu: lets modules add items to the link, at the same
      // point of the build (Redmine #72192).
      $this->moduleHandler?->alter('simplify_menu_simplified_link', $simplifiedLink, $item->link);

      $current_path = \Drupal::request()->getRequestUri();
      if ($current_path == $simplifiedLink['url']) {
        $simplifiedLink['active'] = TRUE;
      }

      $plugin_id = $item->link->getPluginId();
      if (isset($this->activeMenuTree[$plugin_id]) && $this->activeMenuTree[$plugin_id] == TRUE) {
        $simplifiedLink['active_trail'] = TRUE;
      }

      if ($item->hasChildren) {
        $simplifiedLink[$submenuKey] = $this->simplifyLinks($item->subtree);
      }
      $this->alterLink($simplifiedLink, $entity, $item);
      $result[] = $simplifiedLink;
    }

    return $result;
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
    $this->moduleHandler?->alter('vactory_menu_link', $link, $entity, $item);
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
    $this->menuId = $menuId;
    $this->menuFields = $this->entityFieldManager->getFieldDefinitions('menu_link_content', $menuId);

    return parent::getMenuTree($menuId);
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
