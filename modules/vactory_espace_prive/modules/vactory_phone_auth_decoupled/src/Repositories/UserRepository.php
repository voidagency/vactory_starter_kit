<?php

namespace Drupal\vactory_phone_auth_decoupled\Repositories;

use Drupal\Core\Session\AccountInterface;
use Drupal\simple_oauth_password_grant\Repository\UserRepository as PasswordGrantUserRepository;

/**
 * User repository of the password grant, with login by phone number.
 *
 * The user name or email is looked up first (simple_oauth_password_grant).
 * Only when no account matches, and phone_auth_enable is on, a numeric
 * username is looked up in field_telephone: exactly one account must hold
 * the number, otherwise nobody is logged in. The password check, the flood
 * control and the status check stay those of simple_oauth_password_grant.
 */
class UserRepository extends PasswordGrantUserRepository {

  /**
   * {@inheritdoc}
   */
  protected function getAccount(string $usernameOrEmail): ?AccountInterface {
    $account = parent::getAccount($usernameOrEmail);
    if ($account || !is_numeric($usernameOrEmail) || !$this->phoneLoginEnabled()) {
      return $account;
    }
    $accounts = $this->entityTypeManager->getStorage('user')
      ->loadByProperties(['field_telephone' => $usernameOrEmail]);
    $phone_account = count($accounts) === 1 ? reset($accounts) : NULL;
    return $phone_account && $phone_account->isActive() ? $phone_account : NULL;
  }

  /**
   * Whether the login by phone number is enabled.
   */
  protected function phoneLoginEnabled(): bool {
    return (int) $this->configFactory->get('vactory_phone_auth_decoupled.settings')->get('phone_auth_enable') === 1;
  }

}
