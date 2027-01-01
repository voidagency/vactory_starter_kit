<?php

/**
 * @file
 * Hooks provided by the vactory_core module.
 */

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Alters the fields of a user account that everyone can read.
 *
 * The other fields are read by the account itself and by the accounts that
 * administer users. The list can also be extended in settings.php with
 * $settings['vactory_core_public_user_fields'].
 *
 * @param string[] $fields
 *   Names of the public fields of a user account.
 *
 * @see \Drupal\vactory_core\Access\UserFieldAccess
 */
function hook_vactory_core_public_user_fields_alter(array &$fields) {
  $fields[] = 'field_job_title';
}

/**
 * Alters a link of the menus built by simplify_menu.
 *
 * Called for each link of the tree returned by the simplify_menu.menu_items
 * service (getMenuTree(), Twig function simplify_menu()), once the link is
 * kept: disabled links, links the current user cannot access and links
 * restricted to other roles (menu_role_show_role) are removed before, and
 * never reach this hook. The submenu of the link is already built.
 *
 * Not called for the menus of the decoupled front (route /_menus of
 * vactory_decoupled): see hook_menu_api_alter().
 *
 * The menu is cached with the page or the block that shows it, per path,
 * language and access to its links: not per user. A change that depends on
 * anything else (the account, its roles or subscriptions, a setting, a date)
 * must be declared in $cacheability, or the menu built for a user is served
 * to the others: the user cache context for a change per account, the cache
 * tag of the entity or config read, a max-age for a change in time.
 *
 * @param array $link
 *   The simplified link: text, url, options, fields, active, active_trail and
 *   submenu. Keys can be added or changed.
 * @param \Drupal\menu_link_content\MenuLinkContentInterface|null $entity
 *   The menu link content entity, in the current language; NULL for a link
 *   that is not a menu_link_content (links.menu.yml of a module).
 * @param \Drupal\Core\Menu\MenuLinkTreeElement $item
 *   The element of the menu tree.
 * @param \Drupal\Core\Cache\CacheableMetadata|null $cacheability
 *   The cacheability of the change, added to the menu (since 3.4.2). An
 *   implementation written for an earlier version, with three parameters,
 *   keeps working.
 *
 * @see \Drupal\vactory_core\MenuItems::alterLink()
 */
function hook_vactory_menu_link_alter(array &$link, ?\Drupal\menu_link_content\MenuLinkContentInterface $entity, \Drupal\Core\Menu\MenuLinkTreeElement $item, ?\Drupal\Core\Cache\CacheableMetadata $cacheability = NULL) {
  if ($entity && $entity->hasField('field_icon') && !$entity->get('field_icon')->isEmpty()) {
    $link['icon'] = $entity->get('field_icon')->value;
  }
  // The plugin id identifies links that are not menu_link_content entities.
  $link['plugin_id'] = $item->link->getPluginId();

  // A change per account: the menu varies by user, and follows the account.
  if ($link['url'] === '/account') {
    $account = \Drupal::currentUser();
    $cacheability?->addCacheContexts(['user']);
    $cacheability?->addCacheTags(['user:' . $account->id()]);
    if ($account->isAuthenticated()) {
      $link['text'] = $account->getDisplayName();
    }
  }
}

/**
 * @} End of "addtogroup hooks".
 */
