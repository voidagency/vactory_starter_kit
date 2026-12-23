<?php

namespace Drupal\Tests\vactory_user\ExistingSite;

use Drupal\Core\Url;
use Drupal\user\UserInterface;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Password login on the user login form, by e-mail or by username.
 *
 * The form of the profile asks for "your e-mail address or username". Up to
 * 3.3.0 (email_registration 1.x), both worked. email_registration 2.x
 * replaces the user.auth service: from 2.0.0-rc10 it finds the account by
 * e-mail only, unless "login_with_username" is on, so no password login
 * worked any more (vactory_user rewrites the e-mail into the username before
 * authentication). vactory_user turns the setting on (Redmine #72633).
 *
 * The form is submitted over HTTP, as a visitor does.
 *
 * @group vactory_user
 */
class LoginWithEmailOrUsernameTest extends ExistingSiteBase {

  /**
   * The test account.
   *
   * @var \Drupal\user\UserInterface
   */
  private UserInterface $account;

  /**
   * Its password, drawn for each run.
   *
   * @var string
   */
  private string $password;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!\Drupal::moduleHandler()->moduleExists('email_registration')) {
      $this->markTestSkipped('email_registration is installed by the profile.');
    }
    $suffix = bin2hex(random_bytes(4));
    $this->password = bin2hex(random_bytes(16));
    // A username that is not the local part of the e-mail address.
    $this->account = $this->createUser([], 'login-test-' . $suffix, FALSE, [
      'mail' => 'login-' . $suffix . '@example.com',
      'pass' => $this->password,
    ]);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    // Failed attempts of this test must not count against later requests.
    \Drupal::database()->delete('flood')
      ->condition('event', [
        'user.failed_login_ip',
        'user.failed_login_user',
        'user.http_login',
      ], 'IN')
      ->execute();
    parent::tearDown();
  }

  /**
   * The e-mail address and the password open a session.
   */
  public function testLoginWithEmail(): void {
    $this->submitLogin($this->account->getEmail(), $this->password);
    $this->assertLoggedIn();
  }

  /**
   * The username and the password open a session.
   */
  public function testLoginWithUsername(): void {
    $this->submitLogin($this->account->getAccountName(), $this->password);
    $this->assertLoggedIn();
  }

  /**
   * A wrong password opens no session, by e-mail or by username.
   */
  public function testWrongPasswordIsRefused(): void {
    foreach ([$this->account->getEmail(), $this->account->getAccountName()] as $identifier) {
      $this->submitLogin($identifier, 'wrong-' . $this->password);
      $this->assertSame(0, $this->sessionCount(), 'No session for a wrong password.');
      $this->assertSession()->fieldExists('pass');
    }
  }

  /**
   * Submits the login form of the site.
   */
  private function submitLogin(string $name, string $password): void {
    // A module may move the route (vactory_espace_prive: /espace-prive/login).
    $this->drupalGet(Url::fromRoute('user.login'));
    $this->submitForm(['name' => $name, 'pass' => $password], 'edit-submit');
  }

  /**
   * The test account has a session on the site.
   */
  private function assertLoggedIn(): void {
    $this->assertSame(1, $this->sessionCount(), 'The login form opened a session for the account. Page: ' . $this->getSession()->getCurrentUrl());
  }

  /**
   * Number of sessions of the test account.
   */
  private function sessionCount(): int {
    return (int) \Drupal::database()->select('sessions')
      ->condition('uid', $this->account->id())
      ->countQuery()
      ->execute()
      ->fetchField();
  }

}
