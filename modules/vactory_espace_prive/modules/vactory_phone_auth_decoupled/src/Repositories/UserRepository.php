<?php

namespace Drupal\vactory_phone_auth_decoupled\Repositories;

use Drupal\Core\Session\AccountInterface;
use Drupal\simple_oauth_password_grant\Repository\UserRepository as PasswordGrantUserRepository;

/**
 * User repository of the password grant, with login by phone number.
 *
 * When phone_auth_enable is on, a numeric username is looked up in
 * field_telephone; the password check, the flood control and the status
 * check stay those of simple_oauth_password_grant.
 */
class UserRepository extends PasswordGrantUserRepository {

  /**
   * {@inheritdoc}
   */
  protected function getAccount(string $usernameOrEmail): ?AccountInterface {
    $enabled = (int) $this->configFactory->get('vactory_phone_auth_decoupled.settings')->get('phone_auth_enable') === 1;
    if ($enabled && is_numeric($usernameOrEmail)) {
      $account = $this->getAccountByProperty('field_telephone', $usernameOrEmail);
      if ($account) {
        return $account;
      }
    }
    return parent::getAccount($usernameOrEmail);
  }

}
