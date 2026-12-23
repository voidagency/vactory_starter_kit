<?php

namespace Drupal\vactory_content_access\Services;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxy;
use Drupal\node\Entity\Node;
use Drupal\user\Entity\User;
use Drupal\Core\Extension\ModuleHandlerInterface;

/**
 * Class for managing vactory content Access.
 *
 * @package Drupal\vactory_content_access\Services
 */
class VactoryNodeAccessCheck {

  /**
   * The current user ID.
   *
   * @var string
   */
  protected $currentUserId;

  /**
   * Current user object.
   *
   * @var \Drupal\user\Entity\User
   */
  protected $currentUserObject;

  /**
   * Entity manager object.
   *
   * @var \Drupal\Core\Entity\EntityTypeManager
   */
  protected $entityTypeManager;

  /**
   * The module handler.
   *
   * @var \Drupal\Core\Extension\ModuleHandlerInterface
   */
  protected $moduleHandler;

  /**
   * The vactory node access check construct.
   */
  public function __construct(AccountProxy $account, EntityTypeManagerInterface $entityTypeManager, ModuleHandlerInterface $module_handler) {
    $this->currentUserId = $account->id();
    $this->entityTypeManager = $entityTypeManager;
    $this->moduleHandler = $module_handler;
    $this->currentUserObject = $this->entityTypeManager->getStorage('user')
      ->load($this->currentUserId);
  }

  /**
   * Check if the given node is accessible or not.
   */
  public function isAccessible(Node $node, $bundleFilter, $fieldUserGroupName, $fieldExtraUsersName, $fieldAccessByRolesName = NULL, ?User $user = NULL) {
    if (!in_array($node->bundle(), $bundleFilter)) {
      return NULL;
    }
    // The given user is checked without becoming the current one: a later
    // call without user still checks the current user.
    $account = $user ?? $this->currentUserObject;
    $current_user_id = isset($user) ? $user->id() : $this->currentUserId;
    // Grant access to the user having uid = 1, whether its ID is an integer
    // (entity just created) or a string (loaded) (Redmine #73033).
    if ((int) $current_user_id === 1) {
      return TRUE;
    }
    $node_groups = $this->targetIds($node->get($fieldUserGroupName)->getValue());
    $current_user_groups = $account && $account->hasField('field_user_groups') ? $this->targetIds($account->get('field_user_groups')->getValue()) : [];
    $extra_users = $this->targetIds($node->get($fieldExtraUsersName)->getValue());
    // Accessible using the user group field, then the extra users field.
    $is_accessible = count(array_intersect($current_user_groups, $node_groups)) > 0
      || in_array($current_user_id, $extra_users);
    if (!$is_accessible && $fieldAccessByRolesName) {
      $is_accessible = $this->isAccessibleByRoles($node, $fieldAccessByRolesName, $account ? $account->getRoles() : [], empty($node_groups) && empty($extra_users));
    }
    $key = $node->get('field_content_access_custom')->value;
    if (!empty($key)) {
      // Check if accessible by custom hook.
      $this->moduleHandler->alter('vactory_content_access', $is_accessible, $key, $node);
    }
    return $is_accessible;
  }

  /**
   * Checks the roles condition of a node.
   *
   * @param \Drupal\node\Entity\Node $node
   *   The node.
   * @param string $field_name
   *   The allowed roles field.
   * @param string[] $user_roles
   *   The roles of the checked user.
   * @param bool $no_other_rule
   *   Whether the node has no group and no extra user.
   *
   * @return bool
   *   Whether the roles grant the access.
   */
  protected function isAccessibleByRoles(Node $node, string $field_name, array $user_roles, bool $no_other_rule): bool {
    $node_allowed_roles = $this->targetIds($node->get($field_name)->getValue());
    // Grant access to all users if the node allowed roles are not defined.
    if (empty($node_allowed_roles)) {
      return $no_other_rule;
    }
    // TRUE, 1 or "1": the value depends on whether the node was reloaded
    // (Redmine #73033).
    $is_negate_roles = (bool) $node->get("field_content_access_negate_roles")->value;
    $role_intersect = count(array_intersect($user_roles, $node_allowed_roles)) > 0;
    return $role_intersect ? !$is_negate_roles : $is_negate_roles;
  }

  /**
   * Returns the target IDs of entity reference field values.
   */
  protected function targetIds(array $values): array {
    return array_map(fn($el) => $el['target_id'], $values);
  }

}
