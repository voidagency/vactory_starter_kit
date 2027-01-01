<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\Tests\vactory_decoupled\Traits\OauthHttpTrait;
use Drupal\user\UserInterface;

/**
 * A successful front login clears the failures of its account (Redmine #73639).
 *
 * Like the login form of core: the failures counted on an account
 * (user.failed_login_user) are cleared once it logs in, so that occasional
 * failures between successful logins do not add up to a block. Requests go
 * over HTTP to /oauth/login-token, as the front sends them.
 *
 * @group vactory_decoupled
 * @group vactory_auth_characterization
 */
class LoginTokenFloodClearTest extends VactoryExistingSiteBase {

  use OauthHttpTrait;

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = [
    'vactory_decoupled',
    'simple_oauth',
    'consumers',
    'flood_control',
  ];

  /**
   * Password of the test account.
   */
  private const PASSWORD = 'Test-Pass-73639!';

  /**
   * Failures allowed per account.
   */
  private const USER_LIMIT = 5;

  /**
   * Flood events written by a login.
   */
  private const FLOOD_EVENTS = [
    'user.failed_login_ip',
    'user.failed_login_user',
    'oauth2_password_grant.failed_login_ip',
    'oauth2_password_grant.failed_login_user',
  ];

  /**
   * The test account.
   */
  private UserInterface $account;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // No captcha in the test: the login route is taken off the routes
    // protected by captcha.
    $this->modifyConfigValue('vactory_decoupled.settings', 'routes', '');
    $this->modifyConfigValue('user.flood', 'user_limit', self::USER_LIMIT);
    // High IP limit: only the per-account control is measured.
    $this->modifyConfigValue('user.flood', 'ip_limit', 100);
    $this->setUpOauth();
    $this->clearFlood();
    $this->account = $this->createUser([], NULL, FALSE, ['pass' => self::PASSWORD]);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    try {
      $this->clearFlood();
      $this->tearDownOauth();
    }
    finally {
      parent::tearDown();
    }
  }

  /**
   * Removes the flood events of logins.
   */
  private function clearFlood(): void {
    $database = \Drupal::database();
    // The table is created at the first flood event.
    if ($database->schema()->tableExists('flood')) {
      $database->delete('flood')->condition('event', self::FLOOD_EVENTS, 'IN')->execute();
    }
  }

  /**
   * Password login of the test account on /oauth/login-token.
   *
   * @return array
   *   Status and error code of the response, and its raw body.
   */
  private function login(string $password): array {
    $response = $this->frontLogin([
      'grant_type' => 'password',
      'username' => $this->account->getAccountName(),
      'password' => $password,
    ]);
    return [$response['status'], $response['body']['error'] ?? NULL, $response['raw']];
  }

  /**
   * Fails a number of times, each answered as a wrong password.
   */
  private function failLogins(int $count): void {
    for ($i = 1; $i <= $count; $i++) {
      [$status, $error, $raw] = $this->login('wrong');
      $this->assertSame([400, 'invalid_grant'], [$status, $error], "Failure $i: $raw");
    }
  }

  /**
   * Failures before a successful login no longer count after it.
   */
  public function testSuccessClearsFailures(): void {
    $this->failLogins(self::USER_LIMIT - 1);
    [$status, , $raw] = $this->login(self::PASSWORD);
    $this->assertSame(200, $status, $raw);
    // Before the fix, the second of these was refused as flooded.
    $this->failLogins(self::USER_LIMIT - 1);
  }

  /**
   * Failures in a row still block the account, even with its password.
   */
  public function testConsecutiveFailuresStillBlock(): void {
    $this->failLogins(self::USER_LIMIT);
    [$status, $error, $raw] = $this->login(self::PASSWORD);
    $this->assertSame([400, 'flood_control_error'], [$status, $error], $raw);
  }

}
