<?php

namespace Drupal\vactory_admin_hardening\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Routing\Access\AccessInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\user\UserInterface;

/**
 * Asks for the "update" access to the account of a translation page.
 *
 * Used by UserTranslationRouteSubscriber on the translation pages of an
 * account, on top of the requirements of core.
 */
class UserTranslationAccessCheck implements AccessInterface {

  /**
   * Whether the current account may update the account of the page.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The current account.
   * @param \Drupal\user\UserInterface|null $user
   *   The account of the page, from the route parameter.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   Allowed when the entity access of the account allows "update".
   */
  public function access(AccountInterface $account, ?UserInterface $user = NULL): AccessResultInterface {
    if ($user === NULL) {
      return AccessResult::neutral();
    }
    return $user->access('update', $account, TRUE);
  }

}
