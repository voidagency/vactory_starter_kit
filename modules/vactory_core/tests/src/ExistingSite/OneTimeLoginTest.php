<?php

namespace Drupal\Tests\vactory_core\ExistingSite;

use Drupal\Tests\vactory_core\Traits\OneTimeLoginTrait;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * The shared one-time login of the ExistingSite tests.
 *
 * An ExistingSite test class logs in through the trait of vactory_core (Redmine
 * #71449). The session is authenticated as the account of the one-time link,
 * drupalLogin() not being usable on a decoupled site.
 *
 * @group vactory_core
 */
class OneTimeLoginTest extends ExistingSiteBase {

  use OneTimeLoginTrait;

  /**
   * The session is authenticated as the account of the one-time link.
   */
  public function testLoginAsAuthenticatesTheSession(): void {
    $account = $this->createUser(['access content']);
    $this->loginAs($account);
    $this->assertSame($account->id(), $this->loggedInUser->id());
    $this->assertTrue($this->drupalUserIsLoggedIn($account));
    // The login went through the one-time link: it lands on its destination,
    // the session token, and not on the front page drupalLogin() would use.
    $this->assertStringContainsString(
      'session/token',
      $this->getSession()->getCurrentUrl()
    );
  }

  /**
   * Two accounts in a row: each one-time link logs in its own account.
   */
  public function testLoginAsWithTwoAccounts(): void {
    $first = $this->createUser(['access content']);
    $second = $this->createUser(['access content']);
    $this->loginAs($first);
    $this->assertTrue($this->drupalUserIsLoggedIn($first));
    // The one-time login route refuses a logged-in browser (403), so the
    // session is closed before the next account logs in.
    $this->drupalLogout();
    $this->loginAs($second);
    $this->assertTrue($this->drupalUserIsLoggedIn($second));
    $this->assertSame($second->id(), $this->loggedInUser->id());
    // The browser session is the one of the second account: the cookie was
    // replaced by the last one-time link.
    $cookie = \Drupal::service('session_configuration')->getOptions(\Drupal::request())['name'];
    $this->assertNotSame($first->sessionId, $this->getSession()->getCookie($cookie));
  }

}
