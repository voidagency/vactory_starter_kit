<?php

namespace Drupal\Tests\vactory_user\ExistingSite;

use Drupal\Core\Url;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\Request;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Persistent login on a site with and without tfa (Redmine #73579).
 *
 * The "Remember me" cookie of persistent_login opens a session without the
 * login form. On a site with tfa, it is turned off by vactory_user: the
 * cookie opens no session and the login form sets no new one. Without tfa,
 * persistent login works as before.
 *
 * The site is reached over HTTP, as a visitor does. The tests with tfa need
 * the module in the codebase: they enable it, then uninstall it.
 *
 * @group vactory_user
 */
class PersistentLoginTfaTest extends ExistingSiteBase {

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
   * Modules enabled by the test, uninstalled at the end.
   *
   * @var string[]
   */
  private array $installedModules = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->password = bin2hex(random_bytes(16));
    $this->account = $this->createUser([], 'pl-tfa-' . bin2hex(random_bytes(4)), FALSE, [
      'pass' => $this->password,
    ]);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::database()->delete('persistent_login')
      ->condition('uid', $this->account->id())
      ->execute();
    if ($this->installedModules) {
      \Drupal::service('module_installer')->uninstall(array_reverse($this->installedModules));
    }
    parent::tearDown();
  }

  /**
   * Without tfa, a persistent login cookie opens a session.
   */
  public function testCookieOpensSessionWithoutTfa(): void {
    if (\Drupal::moduleHandler()->moduleExists('tfa')) {
      $this->markTestSkipped('tfa is enabled on this site.');
    }
    $this->visitWithPersistentLoginCookie();
    $this->assertSame(1, $this->sessionCount(), 'The cookie opened a session. Page: ' . $this->getSession()->getCurrentUrl());
  }

  /**
   * Without tfa, "Remember me" on the login form stores a token.
   */
  public function testRememberMeWithoutTfa(): void {
    if (\Drupal::moduleHandler()->moduleExists('tfa')) {
      $this->markTestSkipped('tfa is enabled on this site.');
    }
    $this->drupalGet(Url::fromRoute('user.login'));
    // Sent by hand: the login template of a theme may not print the checkbox.
    $this->postLoginForm(TRUE);
    $this->assertSame(1, $this->sessionCount(), 'The login form opened a session.');
    $this->assertSame(1, $this->tokenCount(), 'A persistent login token was stored.');
  }

  /**
   * With tfa, a persistent login cookie opens no session.
   */
  public function testCookieOpensNoSessionWithTfa(): void {
    $this->enableTfa();
    $this->visitWithPersistentLoginCookie();
    $this->assertSame(0, $this->sessionCount(), 'The cookie opened no session.');
    $this->assertSession()->fieldExists('pass');
  }

  /**
   * With tfa, "Remember me" is gone and a submitted value stores no token.
   */
  public function testRememberMeIgnoredWithTfa(): void {
    $this->enableTfa();
    $this->drupalGet(Url::fromRoute('user.login'));
    $this->assertSession()->fieldNotExists('persistent_login');
    // Sent by hand, even though the form no longer has the checkbox.
    $this->postLoginForm(TRUE);
    $this->assertSame(1, $this->sessionCount(), 'The login form opened a session.');
    $this->assertSame(0, $this->tokenCount(), 'No persistent login token was stored.');
  }

  /**
   * Enables tfa, or skips the test when it is not in the codebase.
   */
  private function enableTfa(): void {
    if (\Drupal::moduleHandler()->moduleExists('tfa')) {
      return;
    }
    if (!\Drupal::service('extension.list.module')->exists('tfa')) {
      $this->markTestSkipped('tfa is not in the codebase.');
    }
    $before = array_keys(\Drupal::moduleHandler()->getModuleList());
    \Drupal::service('module_installer')->install(['tfa']);
    $this->installedModules = array_values(array_diff(array_keys(\Drupal::moduleHandler()->getModuleList()), $before));
  }

  /**
   * Visits the account page with a valid persistent login cookie only.
   *
   * The token is created as persistent_login does when "Remember me" is
   * checked: for example before tfa was enabled.
   */
  private function visitWithPersistentLoginCookie(): void {
    $token = \Drupal::service('persistent_login.token_manager')->createNewTokenForUser($this->account->id());
    $name = \Drupal::service('persistent_login.cookie_helper')->getCookieName(Request::create($this->baseUrl . '/'));
    $this->drupalGet(Url::fromRoute('user.login'));
    $this->getSession()->setCookie($name, (string) $token);
    $this->drupalGet(Url::fromRoute('user.page'));
  }

  /**
   * Posts the login form shown on the current page.
   *
   * @param bool $remember
   *   Whether to send persistent_login=1, shown on the form or not.
   */
  private function postLoginForm(bool $remember): void {
    $form = $this->getSession()->getPage()->find('css', 'form#user-login-form');
    $this->assertNotNull($form, 'The login form is on the page.');
    $fields = [];
    foreach ($form->findAll('css', 'input[type="hidden"]') as $hidden) {
      $fields[$hidden->getAttribute('name')] = $hidden->getValue();
    }
    $submit = $form->find('css', '[name="op"]');
    $fields['op'] = $submit?->getValue();
    $fields['name'] = $this->account->getAccountName();
    $fields['pass'] = $this->password;
    if ($remember) {
      $fields['persistent_login'] = '1';
    }
    $action = $form->getAttribute('action') ?: $this->getSession()->getCurrentUrl();
    $this->getSession()->getDriver()->getClient()->request('POST', $this->getAbsoluteUrl($action), $fields);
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

  /**
   * Number of persistent login tokens of the test account.
   */
  private function tokenCount(): int {
    return (int) \Drupal::database()->select('persistent_login')
      ->condition('uid', $this->account->id())
      ->countQuery()
      ->execute()
      ->fetchField();
  }

}
