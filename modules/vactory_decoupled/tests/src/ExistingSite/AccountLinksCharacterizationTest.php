<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\Core\Url;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\Tests\vactory_decoupled\Traits\OauthHttpTrait;
use Drupal\user\UserInterface;
use Drupal\webform\Entity\Webform;

/**
 * Account links and lookups of the decoupled site, from A to Z.
 *
 * Every path of the profile that hashes a one-time link or looks an account
 * up by name or mail, taken over HTTP as the front or a visitor takes it:
 * - links of the user mails (_vactory_decoupled_user_mail_tokens(), the
 *   token callback of the mails sent with BASE_FRONTEND_URL): password reset
 *   link exchanged for a token (POST /oauth/one-time-token), valid, reused,
 *   expired, for another account; the same hash accepted by the login link
 *   of core; cancel link accepted by core, in the language asked; account
 *   verification link (/api/account/verify);
 *   - OTP login: /api/otp/validate gives a link exchanged for a token;
 *   - login form by name or mail (vactory_user), unknown and blocked accounts;
 *   - registration webform with a mail already used (espace privé).
 *
 * No link, hash, token or password is printed: failure messages give the
 * status and the error only.
 *
 * Characterization (Redmine #72292): written and passed on the code that
 * called user_pass_rehash(), user_cancel_url(), user_load_by_name() and
 * user_load_by_mail(), unchanged with CoreCompat and loadByProperties().
 *
 * @group vactory_decoupled
 */
class AccountLinksCharacterizationTest extends VactoryExistingSiteBase {

  use OauthHttpTrait;

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = [
    'vactory_decoupled',
    'simple_oauth',
    'consumers',
    'vactory_otp',
  ];

  /**
   * Mail tokens of the decoupled site.
   */
  private const TOKENS = '[user:one-time-login-url]|[user:cancel-url]|[user:registrationpassword-url]';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // No captcha in the test: the routes are taken off the protected routes.
    $this->modifyConfigValue('vactory_decoupled.settings', 'routes', '');
    $this->setUpOauth();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->tearDownOauth();
    // Failed attempts of this test must not count against later requests.
    $database = \Drupal::database();
    if ($database->schema()->tableExists('flood')) {
      $events = ['user.failed_login_ip', 'user.failed_login_user', 'user.http_login'];
      $database->delete('flood')->condition('event', $events, 'IN')->execute();
    }
    parent::tearDown();
  }

  /**
   * Password reset link of the mails: one token, then refused once used.
   */
  public function testPasswordResetLink(): void {
    $account = $this->createUser();
    $link = $this->mailLinks($account)['reset'];
    $this->assertSame(['uid', 'timestamp', 'hash_expire', 'hash'], array_keys($link));
    $this->assertSame((string) $account->id(), $link['uid']);
    $timeout = (int) \Drupal::config('user.settings')->get('password_reset_timeout');
    $this->assertSame($link['timestamp'] + $timeout, (int) $link['hash_expire']);
    $link = array_diff_key($link, ['hash_expire' => 1]);

    $this->assertSame(200, $this->bearerGet('/oauth/one-time-token-check?' . http_build_query($link), NULL)['status']);
    $this->assertTokenGiven($link, 'valid link');
    // A link can be exchanged again as long as the account did not log in.
    $this->assertTokenGiven($link, 'second exchange before any login');

    // Another account with the hash of this one.
    $other = $this->createUser();
    $this->assertTokenRefused(['uid' => (string) $other->id()] + $link, 'one_time_login_failed', 'other account');
    $this->assertTokenRefused(['hash' => $link['hash'] . 'x'] + $link, 'one_time_login_failed', 'altered hash');

    // Once the account logged in (here by the one-time link of core), the
    // link is used.
    sleep(1);
    $this->logInByOneTimeLink($account);
    $this->assertGreaterThan((int) $link['timestamp'], (int) $this->reload($account)->getLastLoginTime());
    $this->assertTokenRefused($link, 'one_time_login_failed', 'link used by a login');

    // Blocked account.
    $blocked = $this->createUser();
    $blocked_link = array_diff_key($this->mailLinks($blocked)['reset'], ['hash_expire' => 1]);
    $blocked->block()->save();
    $this->assertTokenRefused($blocked_link, 'invalid_user', 'blocked account');
  }

  /**
   * Password reset link older than the timeout, for an account that logged in.
   */
  public function testExpiredPasswordResetLink(): void {
    $this->modifyConfigValue('user.settings', 'password_reset_timeout', 1);
    $account = $this->createUser();
    $account->setLastLoginTime(\Drupal::time()->getRequestTime() - 100)->save();
    $link = array_diff_key($this->mailLinks($account)['reset'], ['hash_expire' => 1]);
    sleep(2);
    $this->assertTokenRefused($link, 'one_time_login_expired', 'expired link');
  }

  /**
   * Cancel link of the mails: core accepts it, in the language asked.
   */
  public function testCancelLink(): void {
    $account = $this->createUser(['cancel account']);
    \Drupal::service('user.data')->set('user', $account->id(), 'cancel_method', 'user_cancel_block');
    $this->logInByOneTimeLink($account);
    // Links are dated after the login, as a mail sent to a logged-in account.
    sleep(1);
    $this->refreshRequestTime();
    $links = $this->mailLinks($account);
    $fr = $this->mailLinks($account, 'fr');

    $path = '/user/' . $account->id() . '/cancel/confirm/';
    $this->assertStringContainsString($path, $links['cancel']);
    $this->assertStringContainsString('/fr' . $path, $fr['cancel']);
    $this->assertMatchesRegularExpression('#^https?://#', $links['cancel'], 'Absolute cancel URL.');

    // Refused: back to the cancel form.
    $this->assertCancelLink($links['cancel'] . 'x', '/user/' . $account->id() . '/cancel', 'altered cancel link');
    $this->assertTrue($this->reload($account)->isActive());
    // Accepted: the account is cancelled (blocked, the method asked) and the
    // batch sends to the front page.
    $this->drupalGet($links['cancel']);
    $this->assertSame(200, $this->getSession()->getStatusCode());
    $this->assertStringNotContainsString('/cancel', (string) parse_url($this->getSession()->getCurrentUrl(), PHP_URL_PATH));
    $this->assertTrue($this->reload($account)->isBlocked());
  }

  /**
   * Account verification link of the mails (user_registrationpassword).
   */
  public function testAccountVerificationLink(): void {
    $account = $this->createUser([], NULL, FALSE, ['status' => 0]);
    $link = $this->mailLinks($account)['verify'];
    $this->assertSame(['uid', 'timestamp', 'hash'], array_keys($link));

    $wrong = $this->verify(['hash' => $link['hash'] . 'x'] + $link);
    $this->assertSame(400, $wrong, 'Altered verification link.');
    $this->assertSame(200, $this->verify($link), 'Verification link.');
    $this->assertTrue($this->reload($account)->isActive());
    $this->assertSame(400, $this->verify($link), 'Verification link used twice.');
  }

  /**
   * OTP login: the link given by /api/otp/validate is exchanged for a token.
   */
  public function testOtpLogin(): void {
    $this->modifyConfigValue('vactory_otp.login_settings', 'expiration', 300);
    $account = $this->createUser();
    $otp = (string) random_int(100000, 999999);
    $account->set('otp', json_encode(['otp' => $otp, 'timestamp' => time()]))->save();

    $wrong = $this->otpValidate($account, $otp === '111111' ? '222222' : '111111');
    $this->assertSame(400, $wrong['status']);
    $this->assertArrayNotHasKey('hash', $wrong['body']);

    $valid = $this->otpValidate($account, $otp);
    $this->assertSame(200, $valid['status'], 'OTP validated.');
    $this->assertSame(['uid', 'timestamp', 'hash'], array_keys($valid['body']));
    $this->assertSame((int) $account->id(), $valid['body']['uid']);
    $link = [
      'uid' => (string) $account->id(),
      'timestamp' => (string) $valid['body']['timestamp'],
      'hash' => $valid['body']['hash'],
    ];
    $this->assertTokenGiven($link, 'OTP link');
    $other = $this->createUser();
    $this->assertTokenRefused(['uid' => (string) $other->id()] + $link, 'one_time_login_failed', 'OTP link, other account');
  }

  /**
   * Login form: by name or by mail; unknown and blocked accounts refused.
   */
  public function testLoginByNameOrMail(): void {
    if (!\Drupal::moduleHandler()->moduleExists('vactory_user')) {
      $this->markTestSkipped('vactory_user is not installed on this site.');
    }
    $suffix = strtolower($this->randomMachineName(8));
    $password = $this->randomMachineName(16) . 'aA1!';
    $account = $this->createUser([], 'links-' . $suffix, FALSE, [
      'mail' => 'links-mail-' . $suffix . '@example.com',
      'pass' => $password,
    ]);
    $this->assertLogin($account, $account->getAccountName(), $password, TRUE, 'by name');
    $this->assertLogin($account, $account->getEmail(), $password, TRUE, 'by mail');
    $this->assertLogin($account, 'links-unknown-' . $suffix . '@example.com', $password, FALSE, 'unknown mail');

    // A name equal to the mail of another account: the account of the mail
    // logs in, not the one of the name.
    $named_like_mail = $this->createUser([], $account->getEmail(), FALSE, [
      'mail' => 'links-other-' . $suffix . '@example.com',
      'pass' => $password . 'b',
    ]);
    $this->assertLogin($account, $account->getEmail(), $password, TRUE, 'mail that is the name of another account');
    $this->assertLogin($named_like_mail, $account->getEmail(), $password . 'b', FALSE, 'name that looks like a mail');

    $account->block()->save();
    $this->assertLogin($account, $account->getEmail(), $password, FALSE, 'blocked account by mail');
    $this->assertLogin($account, $account->getAccountName(), $password, FALSE, 'blocked account by name');
  }

  /**
   * Registration webform: a mail already used is refused, no account created.
   */
  public function testRegistrationWithUsedMail(): void {
    if (!\Drupal::moduleHandler()->moduleExists('vactory_decoupled_espace_prive')
      || !Webform::load('vactory_espace_prive_register')) {
      $this->markTestSkipped('vactory_decoupled_espace_prive or its registration webform is not installed on this site.');
    }
    $this->modifyConfigValue('user.settings', 'register', UserInterface::REGISTER_VISITORS);
    $mail = 'links-used-' . strtolower($this->randomMachineName(8)) . '@example.com';
    $this->createUser([], NULL, FALSE, ['mail' => $mail]);

    $url = Url::fromRoute('vactory_decoupled_webform.webform_submit', [], ['absolute' => TRUE])->toString();
    $response = $this->request('POST', $url . '?_format=json', [
      'form_params' => [
        'webform_id' => 'vactory_espace_prive_register',
        'in_draft' => 'false',
        'field_first_name' => 'Test',
        'field_last_name' => 'Used',
        'mail' => $mail,
        'pass' => $this->randomMachineName(12) . 'aA1!',
      ],
    ]);
    $this->assertSame(400, $response['status']);
    $this->assertStringContainsString('The mail is already in existence, try another one', $response['raw']);
    $this->assertCount(1, \Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['mail' => $mail]));
  }

  /**
   * Links of the mail tokens for an account, as query parameters.
   *
   * @return array
   *   'reset' and 'verify': query parameters of the front links; 'cancel':
   *   the cancel URL.
   */
  private function mailLinks(UserInterface $account, ?string $langcode = NULL): array {
    $options = ['callback' => '_vactory_decoupled_user_mail_tokens', 'clear' => TRUE];
    if ($langcode) {
      $options['langcode'] = $langcode;
    }
    // The mail is built for the account as stored (last login included).
    $text = \Drupal::token()->replace(self::TOKENS, ['user' => $this->reload($account)], $options);
    [$reset, $cancel, $verify] = explode('|', $text);
    parse_str((string) parse_url($reset, PHP_URL_QUERY), $reset_query);
    parse_str((string) parse_url($verify, PHP_URL_QUERY), $verify_query);
    $this->assertStringContainsString('/account/reset-password?', $reset);
    $this->assertStringContainsString('/account/verify?', $verify);
    return [
      'reset' => $reset_query,
      'cancel' => $cancel,
      'verify' => $verify_query,
    ];
  }

  /**
   * Asserts the one-time link is exchanged for a token.
   */
  private function assertTokenGiven(array $link, string $case): void {
    $response = $this->tokenRequest($link);
    $this->assertSame(200, $response['status'], $case . ': ' . ($response['body']['error'] ?? ''));
    $this->assertNotEmpty($response['body']['access_token'] ?? NULL, $case);
  }

  /**
   * Asserts the one-time link is refused with an error.
   */
  private function assertTokenRefused(array $link, string $error, string $case): void {
    $response = $this->tokenRequest($link);
    $this->assertSame(401, $response['status'], $case);
    $this->assertSame($error, $response['body']['error'] ?? NULL, $case);
    $this->assertArrayNotHasKey('access_token', $response['body'], $case);
    $this->assertSame(401, $this->bearerGet('/oauth/one-time-token-check?' . http_build_query($link), NULL)['status'], $case);
  }

  /**
   * Posts the link to the one-time token route with the test client.
   */
  private function tokenRequest(array $link): array {
    return $this->post('/oauth/one-time-token', $link + [
      'client_id' => $this->clientId,
      'client_secret' => $this->clientSecret,
    ]);
  }

  /**
   * Asserts the page the cancel link leads the logged-in account to.
   */
  private function assertCancelLink(string $url, string $expected_path, string $case): void {
    $this->drupalGet($url);
    $this->assertSame(200, $this->getSession()->getStatusCode(), $case);
    $this->assertStringContainsString($expected_path, (string) parse_url($this->getSession()->getCurrentUrl(), PHP_URL_PATH), $case);
  }

  /**
   * Opens the account verification route of the front link.
   */
  private function verify(array $link): int {
    $path = '/api/account/verify/' . $link['uid'] . '/' . $link['timestamp'] . '/' . $link['hash'];
    return $this->request('GET', $path, ['headers' => ['Accept' => 'application/json']])['status'];
  }

  /**
   * Posts an OTP to /api/otp/validate, as the front does.
   */
  private function otpValidate(UserInterface $account, string $otp): array {
    return $this->request('POST', '/api/otp/validate?_format=json', [
      'headers' => ['Content-Type' => 'application/json'],
      'body' => json_encode(['uid' => (string) $account->id(), 'otp' => $otp]),
    ]);
  }

  /**
   * Submits the login form and checks whether the account got a session.
   */
  private function assertLogin(UserInterface $account, string $name, string $password, bool $expected, string $case): void {
    $this->getSession()->reset();
    $this->drupalGet(Url::fromRoute('user.login'));
    $this->submitForm(['name' => $name, 'pass' => $password], 'edit-submit');
    $sessions = (int) \Drupal::database()->select('sessions')
      ->condition('uid', $account->id())
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertSame($expected, $sessions > 0, $case);
    \Drupal::database()->delete('sessions')->condition('uid', $account->id())->execute();
  }

  /**
   * Logs in by the one-time link of core, without following the redirect.
   *
   * With BASE_FRONTEND_URL set, vactory_decoupled sends the user pages to the
   * front. The link is generated with the language prefix of the site.
   */
  private function logInByOneTimeLink(UserInterface $account): void {
    preg_match('#/user/reset/(\d+)/(\d+)/([^/?]+)#', user_pass_reset_url($account), $parts);
    $client = $this->getSession()->getDriver()->getClient();
    $client->followRedirects(FALSE);
    $this->drupalGet(Url::fromRoute('user.reset.login', [
      'uid' => $parts[1],
      'timestamp' => $parts[2],
      'hash' => $parts[3],
    ]));
    $client->followRedirects(TRUE);
  }

  /**
   * Dates the links generated by the test from now, not from its start.
   *
   * Links are dated with the request time; the test process keeps the time
   * it started at.
   */
  private function refreshRequestTime(): void {
    \Drupal::requestStack()->getMainRequest()->server->set('REQUEST_TIME', time());
  }

  /**
   * The account as stored.
   */
  private function reload(UserInterface $account): UserInterface {
    $storage = \Drupal::entityTypeManager()->getStorage('user');
    $storage->resetCache([$account->id()]);
    return $storage->load($account->id());
  }

}
