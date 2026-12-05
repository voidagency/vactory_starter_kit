<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\Core\Url;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\Tests\vactory_decoupled\Traits\OauthHttpTrait;
use Drupal\user\UserInterface;

/**
 * Characterization of the Simple OAuth paths used by the fronts, over HTTP.
 *
 * Freezes the behaviour of the profile on simple_oauth 5 (Redmine #72180)
 * before the move to simple_oauth 6: token issue and refresh, Bearer calls
 * on JSON:API and on a controller route, revocation, and which account
 * changes revoke the tokens (patch "Auth revoke on profile update").
 *
 * @group vactory_decoupled
 * @group vactory_auth_characterization
 */
class OauthTokenCharacterizationTest extends VactoryExistingSiteBase {

  use OauthHttpTrait;

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = [
    'vactory_decoupled',
    'simple_oauth',
    'simple_oauth_revoke',
    'consumers',
    'jsonapi',
  ];

  /**
   * Password of the test account.
   */
  private const PASSWORD = 'Test-Pass-72180!';

  /**
   * The test account.
   */
  private UserInterface $account;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpOauth();
    $this->account = $this->createUser([], NULL, FALSE, ['pass' => self::PASSWORD]);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->tearDownOauth();
    parent::tearDown();
  }

  /**
   * Password grant, then refresh; a used refresh token is refused.
   */
  public function testPasswordGrantAndRefresh(): void {
    $token = $this->passwordToken($this->account->getAccountName(), self::PASSWORD);
    $this->assertSame(200, $token['status'], $token['raw']);
    $this->assertSame('Bearer', $token['body']['token_type']);
    // 300 s (simple_oauth.settings), give or take the request time.
    $this->assertContains($token['body']['expires_in'], [299, 300]);
    $this->assertNotEmpty($token['body']['access_token']);
    $this->assertNotEmpty($token['body']['refresh_token']);

    $refreshed = $this->post('/oauth/token', [
      'grant_type' => 'refresh_token',
      'client_id' => $this->clientId,
      'client_secret' => $this->clientSecret,
      'refresh_token' => $token['body']['refresh_token'],
    ]);
    $this->assertSame(200, $refreshed['status'], $refreshed['raw']);
    $this->assertNotSame($token['body']['access_token'], $refreshed['body']['access_token']);
    $this->assertNotEmpty($refreshed['body']['refresh_token']);

    $again = $this->post('/oauth/token', [
      'grant_type' => 'refresh_token',
      'client_id' => $this->clientId,
      'client_secret' => $this->clientSecret,
      'refresh_token' => $token['body']['refresh_token'],
    ]);
    // simple_oauth 5 (league 8): 401 invalid_request.
    $this->assertSame(400, $again['status'], $again['raw']);
    $this->assertSame('invalid_grant', $again['body']['error']);
  }

  /**
   * Wrong password, unknown client and blocked account.
   */
  public function testPasswordGrantRefusals(): void {
    $wrong = $this->passwordToken($this->account->getAccountName(), 'wrong');
    $this->assertSame(400, $wrong['status'], $wrong['raw']);
    $this->assertSame('invalid_grant', $wrong['body']['error']);
    // Fronts may display "message" (league/oauth2-server 8).
    $this->assertNotEmpty($wrong['body']['message'], $wrong['raw']);

    $client = $this->post('/oauth/token', [
      'grant_type' => 'password',
      'client_id' => 'unknown_' . $this->clientId,
      'client_secret' => $this->clientSecret,
      'username' => $this->account->getAccountName(),
      'password' => self::PASSWORD,
    ]);
    $this->assertSame(401, $client['status'], $client['raw']);
    $this->assertSame('invalid_client', $client['body']['error']);

    // A blocked account gets no token (simple_oauth_password_grant checks
    // the status; simple_oauth 5 issued one, then refused it on use).
    $this->account->block()->save();
    $blocked = $this->passwordToken($this->account->getAccountName(), self::PASSWORD);
    $this->assertSame(400, $blocked['status'], $blocked['raw']);
    $this->assertSame('invalid_grant', $blocked['body']['error']);
  }

  /**
   * Bearer on JSON:API and on the userinfo controller; bad tokens refused.
   */
  public function testBearer(): void {
    $access = $this->accessToken();
    $url = $this->userResourceUrl();

    $own = $this->bearerGet($url, $access, ['Accept' => 'application/vnd.api+json']);
    $this->assertSame(200, $own['status'], $own['raw']);
    $this->assertSame($this->account->getEmail(), $own['body']['data']['attributes']['mail']);

    $anonymous = $this->bearerGet($url, NULL, ['Accept' => 'application/vnd.api+json']);
    $this->assertArrayNotHasKey('mail', $anonymous['body']['data']['attributes'] ?? []);

    $info = $this->bearerGet('/oauth/userinfo', $access);
    $this->assertSame(200, $info['status'], $info['raw']);
    $this->assertSame((string) $this->account->id(), (string) $info['body']['sub']);

    $this->assertSame(401, $this->bearerGet('/oauth/userinfo', $access . 'x')['status']);
    // simple_oauth 5: 406 (no error format for the exception of JSON:API).
    $this->assertSame(401, $this->bearerGet($url, 'not-a-jwt', ['Accept' => 'application/vnd.api+json'])['status']);
    $this->assertSame(403, $this->bearerGet('/oauth/userinfo', NULL)['status']);
  }

  /**
   * Revocation of the access token (simple_oauth_revoke).
   */
  public function testRevoke(): void {
    $token = $this->passwordToken($this->account->getAccountName(), self::PASSWORD)['body'];
    $this->assertSame(200, $this->bearerGet('/oauth/userinfo', $token['access_token'])['status']);

    $revoke = $this->post('/oauth/revoke', [
      'token' => $token['access_token'],
      'client_id' => $this->clientId,
      'client_secret' => $this->clientSecret,
    ]);
    $this->assertSame(200, $revoke['status'], $revoke['raw']);
    $this->assertSame(401, $this->bearerGet('/oauth/userinfo', $token['access_token'])['status']);
  }

  /**
   * A profile change keeps the token; a password change revokes it.
   */
  public function testProfileAndPasswordChange(): void {
    $access = $this->accessToken();
    $url = $this->userResourceUrl();
    $uuid = $this->account->uuid();

    $profile = $this->jsonApiPatch($url, $access, [
      'data' => [
        'type' => 'user--user',
        'id' => $uuid,
        'attributes' => ['timezone' => 'Africa/Casablanca'],
      ],
    ]);
    $this->assertSame(200, $profile['status'], $profile['raw']);
    $this->assertSame(200, $this->bearerGet('/oauth/userinfo', $access)['status'], 'A profile change keeps the session.');

    $password = $this->jsonApiPatch($url, $access, [
      'data' => [
        'type' => 'user--user',
        'id' => $uuid,
        'attributes' => [
          'pass' => ['existing' => self::PASSWORD, 'value' => self::PASSWORD . '-new'],
        ],
      ],
    ]);
    $this->assertSame(200, $password['status'], $password['raw']);
    $this->assertSame(401, $this->bearerGet('/oauth/userinfo', $access)['status'], 'A password change ends the session.');
    $this->assertSame(200, $this->passwordToken($this->account->getAccountName(), self::PASSWORD . '-new')['status']);
  }

  /**
   * Blocking the account, or changing its mail or roles, revokes the token.
   */
  public function testSensitiveChangesRevoke(): void {
    foreach (['mail', 'role', 'block'] as $change) {
      $access = $this->accessToken();
      $account = $this->reloadAccount();
      match ($change) {
        'mail' => $account->setEmail($this->randomMachineName() . '@example.com'),
        'role' => $account->addRole($this->createRole([])),
        'block' => $account->block(),
      };
      $account->save();
      $this->assertSame(401, $this->bearerGet('/oauth/userinfo', $access)['status'], "Token revoked on change: $change.");
    }
  }

  /**
   * A JSON body on /oauth/token (mobile clients may send one).
   */
  public function testJsonBody(): void {
    $response = $this->request('POST', '/oauth/token', [
      'json' => [
        'grant_type' => 'password',
        'client_id' => $this->clientId,
        'client_secret' => $this->clientSecret,
        'username' => $this->account->getAccountName(),
        'password' => self::PASSWORD,
      ],
      'headers' => ['Accept' => 'application/json'],
    ]);
    $this->assertSame(200, $response['status'], 'A JSON body is accepted.');
    $this->assertNotEmpty($response['body']['access_token']);
  }

  /**
   * The roles of the client are not given to the password grant tokens.
   *
   * Simple_oauth 5 gave them to every token of the client; simple_oauth 6
   * reads the scopes of a client only for client_credentials and
   * authorization_code.
   */
  public function testClientRoles(): void {
    $rid = $this->createRole(['administer users']);
    $this->setUpOauth(['password', 'refresh_token'], [$rid]);
    $other = $this->createUser();
    $url = Url::fromRoute('jsonapi.user--user.individual', ['entity' => $other->uuid()])->toString();

    $response = $this->bearerGet($url, $this->accessToken(), ['Accept' => 'application/vnd.api+json']);
    $this->assertSame(200, $response['status'], $response['raw']);
    $this->assertArrayNotHasKey('mail', $response['body']['data']['attributes'], 'Role of the client not applied.');
  }

  /**
   * Returns an access token of the test account.
   */
  private function accessToken(): string {
    $token = $this->passwordToken($this->account->getAccountName(), self::PASSWORD);
    $this->assertSame(200, $token['status'], $token['raw']);
    return $token['body']['access_token'];
  }

  /**
   * Reloads the test account.
   */
  private function reloadAccount(): UserInterface {
    $storage = \Drupal::entityTypeManager()->getStorage('user');
    $storage->resetCache([$this->account->id()]);
    return $storage->load($this->account->id());
  }

  /**
   * JSON:API URL of the test account.
   */
  private function userResourceUrl(): string {
    return Url::fromRoute('jsonapi.user--user.individual', ['entity' => $this->account->uuid()])->toString();
  }

}
