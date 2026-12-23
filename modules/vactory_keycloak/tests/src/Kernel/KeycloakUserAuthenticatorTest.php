<?php

namespace Drupal\Tests\vactory_keycloak\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\social_auth\User\SocialAuthUser;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\vactory_keycloak\User\KeycloakUserAuthenticator;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Account linking by email of the Keycloak login (Redmine #71367, #72183).
 *
 * Calls authenticateUser() of the social_auth.user_authenticator service, as
 * the Keycloak callback does, with the identity KeycloakAuthManager builds.
 * The same path over HTTP with a test Keycloak:
 * KeycloakLoginCharacterizationTest.
 *
 * @group vactory_keycloak
 */
#[RunTestsInSeparateProcesses]
class KeycloakUserAuthenticatorTest extends KernelTestBase {

  /**
   * Message of a login refused because Keycloak did not verify the email.
   */
  private const UNVERIFIED = 'Your email address is not verified in Keycloak. Verify it in your Keycloak account, then sign in again, or contact the administrator.';

  /**
   * Message of the other refused logins.
   */
  private const REFUSED = 'You could not be authenticated, please contact the administrator.';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'social_api',
    'social_auth',
    'vactory_keycloak',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('social_auth');
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'user', 'social_auth']);
    $this->config('user.settings')->set('register', 'visitors')->save();
    $this->container->get('router.builder')->rebuild();
    // The super admin.
    User::create(['name' => 'admin', 'mail' => 'admin@example.test', 'status' => 1])->save();
    Role::create(['id' => 'boss', 'label' => 'Boss', 'is_admin' => TRUE])->save();
  }

  /**
   * Logs in a Keycloak identity; returns the uid of the session.
   */
  protected function login(string $id, string $email, bool $verified, string $network = KeycloakUserAuthenticator::NETWORK): int {
    $authenticator = $this->container->get('social_auth.user_authenticator');
    $authenticator->setPluginId($network);
    // As the network controller does before authenticating.
    $this->container->get('social_auth.data_handler')->setSessionPrefix($network);
    $identity = new SocialAuthUser('kc-' . $id, $id, 'token', $email, NULL, [KeycloakUserAuthenticator::EMAIL_VERIFIED => $verified]);
    $authenticator->authenticateUser($identity);
    $uid = (int) $this->container->get('current_user')->id();
    // Next login starts anonymous.
    $this->container->get('current_user')->setAccount(User::getAnonymousUser());
    return $uid;
  }

  /**
   * Asserts the only error message shown, then clears the messages.
   */
  protected function assertErrorMessage(string $expected): void {
    $messages = array_map('strval', $this->container->get('messenger')->deleteByType('error'));
    $this->assertSame([$expected], $messages);
  }

  /**
   * Links of an account to a network.
   */
  protected function links(int $uid, string $network = KeycloakUserAuthenticator::NETWORK): int {
    return count($this->container->get('entity_type.manager')->getStorage('social_auth')
      ->loadByProperties(['user_id' => $uid, 'plugin_id' => $network]));
  }

  /**
   * Linking by email: verified only, never an admin account.
   */
  public function testLinkByEmail(): void {
    $this->assertInstanceOf(KeycloakUserAuthenticator::class, $this->container->get('social_auth.user_authenticator'));
    $jane = User::create(['name' => 'jane', 'mail' => 'jane@example.test', 'status' => 1]);
    $jane->save();
    $boss = User::create(['name' => 'boss', 'mail' => 'boss@example.test', 'status' => 1, 'roles' => ['boss']]);
    $boss->save();

    // Unverified email: refused, no link, no account; the message says the
    // email must be verified (Redmine #72183).
    $count = count(User::loadMultiple());
    $this->assertSame(0, $this->login('sub-1', 'jane@example.test', FALSE));
    $this->assertSame(0, $this->links((int) $jane->id()));
    $this->assertErrorMessage(self::UNVERIFIED);
    // Admin role, super admin: refused, no link, the generic message (an
    // admin account is not disclosed).
    $this->assertSame(0, $this->login('sub-2', 'boss@example.test', TRUE));
    $this->assertSame(0, $this->links((int) $boss->id()));
    $this->assertErrorMessage(self::REFUSED);
    $this->assertSame(0, $this->login('sub-3', 'admin@example.test', TRUE));
    $this->assertSame(0, $this->links(1));
    $this->assertErrorMessage(self::REFUSED);
    // Super admin with an unverified email: the email message.
    $this->assertSame(0, $this->login('sub-5', 'admin@example.test', FALSE));
    $this->assertErrorMessage(self::UNVERIFIED);
    $this->assertCount($count, User::loadMultiple(), 'No account created.');

    // Verified email: linked and logged in.
    $this->assertSame((int) $jane->id(), $this->login('sub-1', 'jane@example.test', TRUE));
    $this->assertSame(1, $this->links((int) $jane->id()));
    // Once linked, an admin role does not stop the login.
    $jane->addRole('boss')->save();
    $this->assertSame((int) $jane->id(), $this->login('sub-1', 'jane@example.test', FALSE));

    // A new email: an account is created.
    $uid = $this->login('sub-4', 'new@example.test', FALSE);
    $this->assertGreaterThan((int) $boss->id(), $uid);
  }

  /**
   * Other networks keep the social_auth behaviour.
   */
  public function testOtherNetworksUnchanged(): void {
    $boss = User::create(['name' => 'boss', 'mail' => 'boss@example.test', 'status' => 1, 'roles' => ['boss']]);
    $boss->save();
    $this->assertSame((int) $boss->id(), $this->login('g-1', 'boss@example.test', FALSE, 'social_auth_google'));
    $this->assertSame(1, $this->links((int) $boss->id(), 'social_auth_google'));
  }

}
