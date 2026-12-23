<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\Core\Url;
use Drupal\consumers\Entity\Consumer;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\simple_oauth\Oauth2ScopeInterface;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\Tests\vactory_decoupled\Traits\OauthHttpTrait;
use Drupal\user\UserInterface;

/**
 * Client credentials token on /oauth/token, over HTTP (Redmine #72256).
 *
 * The token of the "client_credentials" grant has no user: simple_oauth 6
 * (as 5) leaves its user identifier empty and acts, on each call, as the
 * default user of the client. The private claims hooks of vactory_decoupled
 * and vactory_video_ask loaded a user from that empty identifier: 500.
 *
 * @group vactory_decoupled
 */
class ClientCredentialsTokenTest extends VactoryExistingSiteBase {

  use OauthHttpTrait;

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = [
    'vactory_decoupled',
    'vactory_video_ask',
    'simple_oauth',
    'consumers',
    'jsonapi',
  ];

  /**
   * Password of the test account, generated for each test.
   *
   * @var string
   */
  private string $password;

  /**
   * Default user of the client.
   *
   * @var \Drupal\user\UserInterface
   */
  private UserInterface $defaultUser;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->password = $this->randomMachineName(24);
    $scope = $this->createClientCredentialsScope();
    $this->setUpOauth(['client_credentials', 'password', 'refresh_token'], [], [$scope]);
    $this->defaultUser = $this->createUser([], NULL, FALSE, [
      'pass' => $this->password,
      'field_video_ask' => '{"step":2}',
    ]);
    $consumers = \Drupal::entityTypeManager()->getStorage('consumer')
      ->loadByProperties(['client_id' => $this->clientId]);
    /** @var \Drupal\consumers\Entity\Consumer $consumer */
    $consumer = reset($consumers);
    $this->assertInstanceOf(Consumer::class, $consumer);
    $consumer->set('user_id', $this->defaultUser->id())->save();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->tearDownOauth();
    parent::tearDown();
  }

  /**
   * The token is issued, without profile, and acts as the default user.
   */
  public function testClientCredentialsToken(): void {
    $token = $this->post('/oauth/token', [
      'grant_type' => 'client_credentials',
      'client_id' => $this->clientId,
      'client_secret' => $this->clientSecret,
    ]);
    $this->assertSame(200, $token['status'], substr($token['raw'], 0, 500));
    $this->assertSame('Bearer', $token['body']['token_type']);
    $this->assertNotEmpty($token['body']['access_token']);

    // No user on the token: no subject, no profile claim.
    $claims = $this->jwtClaims($token['body']['access_token']);
    $this->assertArrayNotHasKey('sub', $claims);
    $this->assertArrayNotHasKey('profile', $claims);

    // simple_oauth 6: the call is authenticated as the default user of the
    // client (TokenAuthUser), who sees the email of their own account.
    $url = Url::fromRoute('jsonapi.user--user.individual', ['entity' => $this->defaultUser->uuid()])->toString();
    $own = $this->bearerGet($url, $token['body']['access_token'], ['Accept' => 'application/vnd.api+json']);
    $this->assertSame(200, $own['status'], substr($own['raw'], 0, 500));
    $this->assertSame($this->defaultUser->getEmail(), $own['body']['data']['attributes']['mail']);
  }

  /**
   * A token issued to a user keeps the profile claim of both hooks.
   */
  public function testUserTokenKeepsProfile(): void {
    $token = $this->passwordToken($this->defaultUser->getAccountName(), $this->password);
    $this->assertSame(200, $token['status'], substr($token['raw'], 0, 500));

    $claims = $this->jwtClaims($token['body']['access_token']);
    $this->assertSame((string) $this->defaultUser->id(), (string) $claims['sub']);
    $this->assertSame($this->defaultUser->getEmail(), $claims['profile']['email']);
    // vactory_video_ask.
    $this->assertSame(['step' => 2], $claims['profile']['videoask']);
  }

  /**
   * Decodes the payload of a JWT (signature not checked).
   */
  private function jwtClaims(string $jwt): array {
    $parts = explode('.', $jwt);
    $this->assertCount(3, $parts, 'JWT');
    $payload = base64_decode(strtr($parts[1], '-_', '+/'));
    return json_decode($payload, TRUE) ?? [];
  }

  /**
   * Creates a role scope ("authenticated") open to client_credentials.
   *
   * The "authenticated" scope of the profile is not open to this grant
   * (_vactory_decoupled_user_grant_scopes()): a site gives one to its client.
   */
  private function createClientCredentialsScope(): string {
    $id = 'cc_' . strtolower($this->randomMachineName(8));
    $scope = Oauth2Scope::create([
      'id' => $id,
      'name' => $id,
      'description' => 'Test 72256',
      'grant_types' => ['client_credentials' => ['status' => TRUE]],
      'granularity_id' => Oauth2ScopeInterface::GRANULARITY_ROLE,
      'granularity_configuration' => [Oauth2ScopeInterface::GRANULARITY_ROLE => 'authenticated'],
    ]);
    $scope->save();
    $this->markEntityForCleanup($scope);
    return $id;
  }

}
