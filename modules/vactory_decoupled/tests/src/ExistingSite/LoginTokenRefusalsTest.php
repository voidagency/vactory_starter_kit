<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\Tests\vactory_decoupled\Traits\OauthHttpTrait;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;

/**
 * Refusals of the front login (/oauth/login-token), over HTTP.
 *
 * Unknown account, wrong password, blocked account, flood control and roles
 * excluded from the front login (Redmine #71357). A wrong password gets the
 * same answer whatever the account: before 3.4.2, a blocked account and an
 * account with an excluded role were told so with any password, and the
 * flood control counted only the failures on existing accounts.
 *
 * @group vactory_decoupled
 * @group vactory_auth_characterization
 */
class LoginTokenRefusalsTest extends VactoryExistingSiteBase {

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
   * Password of the test accounts.
   */
  private const PASSWORD = 'Test-Pass-71357!';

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
   * An active account.
   */
  private UserInterface $active;

  /**
   * A blocked account.
   */
  private UserInterface $blocked;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // No captcha in the test: the login route is taken off the routes
    // protected by captcha.
    $this->modifyConfigValue('vactory_decoupled.settings', 'routes', '');
    $this->modifyConfigValue('user.flood', 'user_limit', 3);
    $this->modifyConfigValue('user.flood', 'ip_limit', 100);
    $this->setUpOauth();
    $this->clearFlood();
    $this->active = $this->createUser([], NULL, FALSE, ['pass' => self::PASSWORD]);
    $this->blocked = $this->createUser([], NULL, FALSE, ['pass' => self::PASSWORD, 'status' => 0]);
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
   * Password login on /oauth/login-token.
   */
  private function login(string $name, string $password): array {
    return $this->frontLogin([
      'grant_type' => 'password',
      'username' => $name,
      'password' => $password,
    ]);
  }

  /**
   * Status and error code of a response.
   */
  private function refusal(array $response): array {
    return [$response['status'], $response['body']['error'] ?? NULL];
  }

  /**
   * Wrong password: unknown, active and blocked accounts.
   */
  public function testWrongPassword(): void {
    $unknown = $this->login('unknown-' . $this->randomMachineName(), 'wrong');
    $this->assertSame([400, 'invalid_grant'], $this->refusal($unknown), $unknown['raw']);
    $active = $this->login($this->active->getAccountName(), 'wrong');
    $this->assertSame([400, 'invalid_grant'], $this->refusal($active), $active['raw']);
    $this->assertSame($unknown['body'], $active['body']);

    $blocked = $this->login($this->blocked->getAccountName(), 'wrong');
    $this->assertSame([400, 'invalid_grant'], $this->refusal($blocked), $blocked['raw']);
    $this->assertSame($unknown['body'], $blocked['body']);
    $by_mail = $this->login($this->blocked->getEmail(), 'wrong');
    $this->assertSame($unknown['body'], $by_mail['body'], $by_mail['raw']);
  }

  /**
   * Blocked account, right password.
   */
  public function testBlockedRightPassword(): void {
    $blocked = $this->login($this->blocked->getAccountName(), self::PASSWORD);
    $this->assertSame([403, 'account_blocked'], $this->refusal($blocked), $blocked['raw']);
  }

  /**
   * Flood control: user limit (3 here), for any account.
   */
  public function testFlood(): void {
    $unknown = 'unknown-' . $this->randomMachineName();
    for ($i = 0; $i < 4; $i++) {
      $active = $this->login($this->active->getAccountName(), 'wrong');
      $missing = $this->login($unknown, 'wrong');
      $blocked = $this->login($this->blocked->getAccountName(), 'wrong');
    }
    $this->assertSame([400, 'flood_control_error'], $this->refusal($active), $active['raw']);
    $this->assertSame($active['body'], $missing['body'], $missing['raw']);
    $this->assertSame($active['body'], $blocked['body'], $blocked['raw']);
    // Same name in another case: same counter.
    $upper = $this->login(strtoupper($unknown), 'wrong');
    $this->assertSame($active['body'], $upper['body'], $upper['raw']);
  }

  /**
   * Without flood_control: the core limits apply, logins are not refused.
   *
   * Before 3.4.2 every password login was answered as flooded.
   */
  public function testWithoutFloodControl(): void {
    $installer = \Drupal::service('module_installer');
    $installer->uninstall(['flood_control']);
    try {
      $right = $this->login($this->active->getAccountName(), self::PASSWORD);
      $this->assertSame(200, $right['status'], $right['raw']);
      $wrong = $this->login($this->active->getAccountName(), 'wrong');
      $this->assertSame([400, 'invalid_grant'], $this->refusal($wrong), $wrong['raw']);
    }
    finally {
      $installer->install(['flood_control']);
    }
  }

  /**
   * Gives the active account a role excluded from the front login.
   */
  private function excludeActiveAccount(): void {
    $role = Role::create(['id' => strtolower($this->randomMachineName()), 'label' => 'Excluded']);
    $role->save();
    $this->markEntityForCleanup($role);
    $this->active->addRole($role->id());
    $this->active->save();
    $this->modifyConfigValue('vactory_decoupled.settings', 'auth_roles_excluded', [$role->id()]);
  }

  /**
   * Account with a role excluded from the front login.
   */
  public function testExcludedRole(): void {
    $this->excludeActiveAccount();

    $wrong = $this->login($this->active->getAccountName(), 'wrong');
    $this->assertSame([400, 'invalid_grant'], $this->refusal($wrong), $wrong['raw']);
    $right = $this->login($this->active->getAccountName(), self::PASSWORD);
    $this->assertSame([403, 'auth_access_limit'], $this->refusal($right), $right['raw']);
  }

  /**
   * Excluded role, flooded account: the right password is refused as flooded.
   *
   * The password of such an account is not checked once the account is
   * flooded: the answer is the same for a right and a wrong password.
   */
  public function testExcludedRoleFlood(): void {
    $this->excludeActiveAccount();
    for ($i = 0; $i < 4; $i++) {
      $wrong = $this->login($this->active->getAccountName(), 'wrong');
    }
    $this->assertSame([400, 'flood_control_error'], $this->refusal($wrong), $wrong['raw']);
    $right = $this->login($this->active->getAccountName(), self::PASSWORD);
    $this->assertSame([400, 'flood_control_error'], $this->refusal($right), $right['raw']);
    $this->assertSame($wrong['body'], $right['body']);
  }

  /**
   * Excluded role, login by email: refused like a login by name.
   */
  public function testExcludedRoleByMail(): void {
    $this->excludeActiveAccount();
    $right = $this->login($this->active->getEmail(), self::PASSWORD);
    $this->assertSame([403, 'auth_access_limit'], $this->refusal($right), $right['raw']);
    $wrong = $this->login($this->active->getEmail(), 'wrong');
    $this->assertSame([400, 'invalid_grant'], $this->refusal($wrong), $wrong['raw']);
  }

}
