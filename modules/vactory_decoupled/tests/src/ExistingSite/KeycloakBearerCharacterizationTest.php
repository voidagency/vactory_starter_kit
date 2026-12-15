<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\Core\Site\Settings;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\user\Entity\User;

/**
 * Characterization of the Keycloak Bearer path, against a real Keycloak.
 *
 * Tokens come from a Keycloak realm (direct access grant of a public client)
 * and are sent with "X-Auth-Provider: keycloak", as the fronts do. Freezes
 * account creation, linking by verified email only, and the refusals
 * (Redmine #72180, before simple_oauth 6 and social_auth 4).
 *
 * Needs the site settings KEYCLOAK_ISSUER, KEYCLOAK_JWKS_URI and
 * vactory_test_keycloak (token_url, client_id, users.verified and
 * users.unverified as [name, password]); skipped without them. On a local
 * stack: scripts/stack/keycloak-test-settings <instance> <keycloak-dir>.
 *
 * @group vactory_decoupled
 * @group vactory_auth_characterization
 */
class KeycloakBearerCharacterizationTest extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = ['vactory_decoupled', 'simple_oauth'];

  /**
   * Test Keycloak settings.
   */
  private array $keycloak;

  /**
   * Highest uid before the test: accounts above it are removed.
   */
  private int $maxUid;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->keycloak = Settings::get('vactory_test_keycloak', []);
    if (!$this->keycloak || !Settings::get('KEYCLOAK_ISSUER')) {
      $this->markTestSkipped('No test Keycloak (settings vactory_test_keycloak and KEYCLOAK_ISSUER).');
    }
    foreach ($this->keycloak['users'] as [$name]) {
      if (\Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['name' => $name])) {
        $this->markTestSkipped("An account named $name already exists on the site.");
      }
    }
    $this->maxUid = (int) \Drupal::database()->query('SELECT MAX([uid]) FROM {users}')->fetchField();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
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
   * First call creates the account; the next ones reuse it.
   */
  public function testCreatesThenReuses(): void {
    [$token, $claims] = $this->token('verified');

    $first = $this->userinfo($token);
    $this->assertSame(200, $first['status'], $first['raw']);
    $account = User::load($first['body']['sub']);
    $this->assertSame($claims['preferred_username'], $account->getAccountName());
    $this->assertSame($claims['email'], $account->getEmail());
    $this->assertTrue($account->isActive());

    $second = $this->userinfo($token);
    $this->assertSame((string) $account->id(), (string) $second['body']['sub']);
  }

  /**
   * A verified email links the existing account.
   */
  public function testLinksVerifiedEmail(): void {
    [$token, $claims] = $this->token('verified');
    $existing = $this->createUser([], NULL, FALSE, ['mail' => $claims['email']]);

    $info = $this->userinfo($token);
    $this->assertSame(200, $info['status'], $info['raw']);
    $this->assertSame((string) $existing->id(), (string) $info['body']['sub']);
  }

  /**
   * An unverified email does not link; another account is created.
   */
  public function testUnverifiedEmailNotLinked(): void {
    [$token, $claims] = $this->token('unverified');
    $this->assertEmpty($claims['email_verified']);
    $existing = $this->createUser([], NULL, FALSE, ['mail' => $claims['email']]);

    $info = $this->userinfo($token);
    $this->assertSame(200, $info['status'], $info['raw']);
    $this->assertNotSame((string) $existing->id(), (string) $info['body']['sub']);
    $created = User::load($info['body']['sub']);
    $this->assertSame($claims['preferred_username'], $created->getAccountName());
    $this->assertSame($claims['email'], $created->getEmail());
  }

  /**
   * The super admin is never reached through Keycloak.
   */
  public function testSuperAdminRefused(): void {
    [$token, $claims] = $this->token('verified');
    $admin = User::load(1);
    $mail = $admin->getEmail();
    $admin->setEmail($claims['email'])->save();
    try {
      $this->assertSame(401, $this->userinfo($token)['status']);
    }
    finally {
      User::load(1)->setEmail($mail)->save();
    }
  }

  /**
   * A blocked account is refused.
   */
  public function testBlockedRefused(): void {
    [$token, $claims] = $this->token('verified');
    $this->createUser([], $claims['preferred_username'], FALSE, ['status' => 0]);
    $this->assertSame(401, $this->userinfo($token)['status']);
  }

  /**
   * A forged signature, or a Keycloak token without the provider header.
   */
  public function testInvalidTokens(): void {
    [$token] = $this->token('verified');
    [$head, $payload, $signature] = explode('.', $token);
    $forged = $head . '.' . $payload . '.' . strrev($signature);
    $this->assertSame(401, $this->userinfo($forged)['status']);

    $plain = \Drupal::httpClient()->get($this->baseUrl . '/oauth/userinfo', [
      'headers' => ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'],
      'http_errors' => FALSE,
    ]);
    $this->assertSame(401, $plain->getStatusCode());
    $this->assertSame([], \Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['name' => $this->keycloak['users']['verified'][0]]));
  }

  /**
   * Gets a Keycloak access token and its claims for a test user.
   */
  private function token(string $user): array {
    [$name, $password] = $this->keycloak['users'][$user];
    $response = \Drupal::httpClient()->post($this->keycloak['token_url'], [
      'form_params' => [
        'grant_type' => 'password',
        'client_id' => $this->keycloak['client_id'],
        'username' => $name,
        'password' => $password,
        'scope' => 'openid email profile',
      ],
      'http_errors' => FALSE,
    ]);
    $this->assertSame(200, $response->getStatusCode(), 'Keycloak token for the test user.');
    $token = json_decode((string) $response->getBody(), TRUE)['access_token'];
    $claims = json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), TRUE);
    return [$token, $claims];
  }

  /**
   * Calls /oauth/userinfo with a Keycloak token.
   */
  private function userinfo(string $token): array {
    $response = \Drupal::httpClient()->get($this->baseUrl . '/oauth/userinfo', [
      'headers' => [
        'Authorization' => 'Bearer ' . $token,
        'X-Auth-Provider' => 'keycloak',
        'Accept' => 'application/json',
      ],
      'http_errors' => FALSE,
    ]);
    $raw = (string) $response->getBody();
    return [
      'status' => $response->getStatusCode(),
      'body' => json_decode($raw, TRUE) ?? [],
      'raw' => $raw,
    ];
  }

}
