<?php

namespace Drupal\Tests\vactory_core\Traits;

use Drupal\Core\Session\AccountInterface;

/**
 * Logs in with a one-time login link, for the ExistingSite tests.
 *
 * The drupalLogin() method cannot be used in the decoupled tests: the user
 * page it lands on may redirect to the front, which is not there during the
 * tests. The one-time login link lands on the session token instead.
 *
 * The trait lives in tests/src/Traits of vactory_core, a namespace that every
 * test suite loads (Redmine #71449).
 */
trait OneTimeLoginTrait {

  /**
   * Logs in with a one-time login link.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Account created by createUser().
   */
  protected function loginAs(AccountInterface $account): void {
    $this->drupalGet(user_pass_reset_url($account) . '/login', [
      'query' => ['destination' => 'session/token'],
    ]);
    $cookie = \Drupal::service('session_configuration')->getOptions(\Drupal::request())['name'];
    // @see \Drupal\Tests\UiHelperTrait::drupalUserIsLoggedIn()
    $account->sessionId = $this->getSession()->getCookie($cookie);
    $this->assertTrue($this->drupalUserIsLoggedIn($account));
    $this->loggedInUser = $account;
  }

}
