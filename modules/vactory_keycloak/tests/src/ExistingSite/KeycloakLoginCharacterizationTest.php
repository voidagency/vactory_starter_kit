<?php

namespace Drupal\Tests\vactory_keycloak\ExistingSite;

use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\Tests\vactory_decoupled\Traits\KeycloakBrowserTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use GuzzleHttp\Cookie\CookieJar;

/**
 * Characterization of the Keycloak login of vactory_keycloak (social_auth).
 *
 * Real login on a test Keycloak, over HTTP: user/login/keycloak, the Keycloak
 * form, then the callback. Freezes account creation, reuse and linking, and
 * the refusals (Redmine #72180, before social_auth 4). Skipped without a
 * test Keycloak (scripts/stack/keycloak-test-settings).
 *
 * @group vactory_keycloak
 * @group vactory_auth_characterization
 */
class KeycloakLoginCharacterizationTest extends VactoryExistingSiteBase {

  use KeycloakBrowserTrait;

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = ['vactory_keycloak'];

  /**
   * Highest uid before the test: accounts above it are removed.
   */
  private int $maxUid;

  /**
   * Highest social_auth id before the test: newer links are removed.
   */
  private int $maxLink;

  /**
   * Test Keycloak settings.
   */
  private array $kc;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->kc = $this->keycloakSettings();
    foreach ($this->kc['users'] as [$name]) {
      if (\Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['name' => $name])) {
        $this->markTestSkipped("An account named $name already exists on the site.");
      }
    }
    $this->maxUid = (int) \Drupal::database()->query('SELECT MAX([uid]) FROM {users}')->fetchField();
    $this->maxLink = (int) \Drupal::database()->query('SELECT MAX([id]) FROM {social_auth}')->fetchField();
    [$client_id, $secret] = $this->kc['confidential_client'];
    $this->modifyConfigValue('vactory_keycloak.settings', 'app_server_url', $this->kc['server_url']);
    $this->modifyConfigValue('vactory_keycloak.settings', 'app_realm', $this->kc['realm']);
    $this->modifyConfigValue('vactory_keycloak.settings', 'app_client_id', $client_id);
    $this->modifyConfigValue('vactory_keycloak.settings', 'app_client_secret', $secret);
    $this->modifyConfigValue('vactory_keycloak.settings', 'scopes', 'openid email profile');
    // The site answers the new routes at once (module just installed).
    drupal_flush_all_caches();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (isset($this->maxLink)) {
      $storage = \Drupal::entityTypeManager()->getStorage('social_auth');
      $ids = $storage->getQuery()->accessCheck(FALSE)->condition('id', $this->maxLink, '>')->execute();
      $storage->delete($storage->loadMultiple($ids));
    }
    if (isset($this->maxUid)) {
      $uids = \Drupal::entityQuery('user')->accessCheck(FALSE)
        ->condition('uid', $this->maxUid, '>')->execute();
      foreach (User::loadMultiple($uids) as $account) {
        $account->delete();
      }
    }
    parent::tearDown();
  }

  /**
   * Registration with admin approval (profile default): blocked account.
   */
  public function testCreatesPendingAccount(): void {
    $this->modifyConfigValue('user.settings', 'register', 'visitors_admin_approval');
    $jar = new CookieJar();
    $this->keycloakLogin('/user/login/keycloak', 'verified', $jar);
    $this->assertFalse($this->siteLoggedIn($jar));
    $accounts = \Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['mail' => $this->mail('verified')]);
    $this->assertCount(1, $accounts);
    $this->assertTrue(reset($accounts)->isBlocked());
  }

  /**
   * Open registration: an account, reused at the next login.
   */
  public function testCreatesThenReuses(): void {
    $this->modifyConfigValue('user.settings', 'register', 'visitors');
    $jar = new CookieJar();
    $login = $this->keycloakLogin('/user/login/keycloak', 'verified', $jar);
    $this->assertTrue($this->siteLoggedIn($jar), implode("\n", $login['chain']));
    $uid = $this->currentUid($jar);
    $this->assertGreaterThan($this->maxUid, $uid);
    $account = User::load($uid);
    $this->assertSame($this->mail('verified'), $account->getEmail());

    $again = new CookieJar();
    $this->keycloakLogin('/user/login/keycloak', 'verified', $again);
    $this->assertSame($uid, $this->currentUid($again));
  }

  /**
   * An existing account with the same email is used.
   */
  public function testLinksExistingEmail(): void {
    $existing = $this->createUser([], NULL, FALSE, ['mail' => $this->mail('verified')]);
    $jar = new CookieJar();
    $login = $this->keycloakLogin('/user/login/keycloak', 'verified', $jar);
    $this->assertSame((int) $existing->id(), $this->currentUid($jar), implode("\n", $login['chain']) . strip_tags(substr($login['body'], 0, 3000)));
  }

  /**
   * Unverified email on Keycloak: an existing account with it is not linked.
   *
   * Before 3.4.2 it was linked and logged in (Redmine #71367).
   */
  public function testUnverifiedEmailExistingAccount(): void {
    $existing = $this->createUser([], NULL, FALSE, ['mail' => $this->mail('unverified')]);
    $jar = new CookieJar();
    $login = $this->keycloakLogin('/user/login/keycloak', 'unverified', $jar);
    $this->assertFalse($this->siteLoggedIn($jar), implode("\n", $login['chain']));
    // The login form says why (Redmine #72183), in English or in French.
    $body = html_entity_decode($login['body'], ENT_QUOTES);
    $shown = str_contains($body, 'not verified in Keycloak')
      || str_contains($body, 'vérifiée dans Keycloak')
      || str_contains($body, 'v\u00e9rifi\u00e9e dans Keycloak');
    $this->assertTrue($shown, "Message on the login form:\n" . implode("\n", $login['chain']));
    $this->assertSame([], $this->links((int) $existing->id()));
    $created = \Drupal::entityQuery('user')->accessCheck(FALSE)->condition('uid', $existing->id(), '>')->execute();
    $this->assertSame([], $created, 'No account created.');
  }

  /**
   * Social Auth links of an account to the Keycloak network.
   */
  private function links(int $uid): array {
    return \Drupal::entityTypeManager()->getStorage('social_auth')
      ->loadByProperties(['user_id' => $uid, 'plugin_id' => 'vactory_keycloak']);
  }

  /**
   * The super admin cannot log in through Keycloak.
   */
  public function testSuperAdminRefused(): void {
    $admin = User::load(1);
    $mail = $admin->getEmail();
    $admin->setEmail($this->mail('verified'))->save();
    try {
      $jar = new CookieJar();
      $this->keycloakLogin('/user/login/keycloak', 'verified', $jar);
      $this->assertFalse($this->siteLoggedIn($jar));
      // The Keycloak identity is not linked to the super admin account
      // (linked before 3.4.2, Redmine #72183).
      $this->assertSame([], $this->links(1));
    }
    finally {
      User::load(1)->setEmail($mail)->save();
    }
  }

  /**
   * An account with an admin role, found by a verified email: not linked.
   *
   * Before 3.4.2 it was linked and logged in (Redmine #72183).
   */
  public function testAdminRoleByEmail(): void {
    $role = Role::create(['id' => strtolower($this->randomMachineName()), 'label' => 'Admin 72183', 'is_admin' => TRUE]);
    $role->save();
    $this->markEntityForCleanup($role);
    $admin = $this->createUser([], NULL, FALSE, ['mail' => $this->mail('verified'), 'roles' => [$role->id()]]);
    $jar = new CookieJar();
    $login = $this->keycloakLogin('/user/login/keycloak', 'verified', $jar);
    $this->assertFalse($this->siteLoggedIn($jar), implode("\n", $login['chain']));
    $this->assertSame([], $this->links((int) $admin->id()));
  }

  /**
   * An admin role given to an account already linked: it still logs in.
   */
  public function testLinkedAccountWithAdminRole(): void {
    $account = $this->createUser([], NULL, FALSE, ['mail' => $this->mail('verified')]);
    $jar = new CookieJar();
    $this->keycloakLogin('/user/login/keycloak', 'verified', $jar);
    $this->assertSame((int) $account->id(), $this->currentUid($jar));
    $this->assertCount(1, $this->links((int) $account->id()));

    $role = Role::create(['id' => strtolower($this->randomMachineName()), 'label' => 'Admin 72183', 'is_admin' => TRUE]);
    $role->save();
    $this->markEntityForCleanup($role);
    User::load($account->id())->addRole($role->id())->save();
    $again = new CookieJar();
    $this->keycloakLogin('/user/login/keycloak', 'verified', $again);
    $this->assertSame((int) $account->id(), $this->currentUid($again));
  }

  /**
   * A blocked account found by email is not logged in.
   */
  public function testBlockedAccountRefused(): void {
    $this->createUser([], NULL, FALSE, ['mail' => $this->mail('verified'), 'status' => 0]);
    $jar = new CookieJar();
    $this->keycloakLogin('/user/login/keycloak', 'verified', $jar);
    $this->assertFalse($this->siteLoggedIn($jar));
  }

  /**
   * Email of a test user in the realm (fixture: <name>@example.com).
   */
  private function mail(string $user): string {
    return $this->kc['users'][$user][0] . '@example.com';
  }

  /**
   * Uid of the session, read from the redirects of /user; 0 when anonymous.
   *
   * /user sends to the account page, or to the espace privé welcome page
   * (/espace-prive/welcome/{uid}) when vactory_espace_prive is enabled.
   */
  private function currentUid(CookieJar $jar): int {
    $url = $this->baseUrl . '/user';
    for ($i = 0; $i < 4 && $url; $i++) {
      $url = $this->absolute($this->hop('GET', $url, $jar)->getHeaderLine('Location'));
      if (preg_match('#/(?:user|welcome)/(\d+)$#', (string) parse_url($url, PHP_URL_PATH), $m)) {
        return (int) $m[1];
      }
    }
    return 0;
  }

}
