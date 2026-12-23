<?php

/**
 * @file
 * Post update functions for Vactory content inline edit.
 */

use Drupal\user\Entity\Role;

/**
 * Grants the inline edit permission to the roles that had the former ones.
 */
function vactory_content_inline_edit_post_update_use_permission() {
  // Permissions required by the routes of the module before this update.
  $former = ['edit content', 'administer site content'];
  $granted = [];
  foreach (Role::loadMultiple() as $role) {
    if (!$role->isAdmin() && array_intersect($former, $role->getPermissions())) {
      $role->grantPermission('use vactory content inline edit')->save();
      $granted[] = $role->id();
    }
  }
  if (!$granted) {
    return 'No role had the former inline edit permissions.';
  }
  return 'Inline edit permission granted to the roles: ' . implode(', ', $granted) . '.';
}
