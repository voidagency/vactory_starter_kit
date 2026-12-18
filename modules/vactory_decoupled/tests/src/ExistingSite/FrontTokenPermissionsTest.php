<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\pathauto\PathautoState;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\simple_oauth\Oauth2ScopeInterface;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\Tests\vactory_decoupled\Traits\OauthHttpTrait;
use Drupal\user\UserInterface;
use Drupal\vactory_api_key_auth\Entity\ApiKey;

/**
 * Permissions of the front token, over HTTP, as the starter calls Drupal.
 *
 * The starter logs in on /oauth/login-token (password or apikey grant) and
 * refreshes on /oauth/token, never with a scope. With simple_oauth 5 the
 * token always had the "authenticated" role, plus the roles of its client;
 * with simple_oauth 6 a token without scope has no permission at all: 403 on
 * the content for every logged-in user (Redmine #72212).
 *
 * @group vactory_decoupled
 * @group vactory_auth_characterization
 */
class FrontTokenPermissionsTest extends VactoryExistingSiteBase {

  use OauthHttpTrait;

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = [
    'vactory_decoupled',
    'vactory_decoupled_router',
    'simple_oauth',
    'consumers',
    'jsonapi',
    'vactory_oauth_apikey',
  ];

  /**
   * Password of the test accounts.
   */
  private const PASSWORD = 'Test-Pass-72212!';

  /**
   * The test account (authenticated only).
   */
  private UserInterface $account;

  /**
   * Refresh token of the last passwordAccessToken() call.
   */
  private string $lastRefreshToken = '';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // No captcha in the test (the starter then sends "undefined"): the login
    // route is taken off the routes protected by captcha.
    $this->modifyConfigValue('vactory_decoupled.settings', 'routes', '');
    $this->setUpOauth(['password', 'refresh_token', 'apikey']);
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
   * Password token and its refresh read content ("access content").
   */
  public function testPasswordTokenReadsContent(): void {
    $node = $this->createPage(TRUE);
    $this->assertContentStatus(200, $node, NULL, 'anonymous');

    $login = $this->frontLogin([
      'grant_type' => 'password',
      'username' => $this->account->getAccountName(),
      'password' => self::PASSWORD,
    ]);
    $this->assertSame(200, $login['status'], $login['raw']);
    $this->assertContentStatus(200, $node, $login['body']['access_token'], 'password');

    $refreshed = $this->frontRefresh($login['body']['refresh_token']);
    $this->assertSame(200, $refreshed['status'], $refreshed['raw']);
    $this->assertContentStatus(200, $node, $refreshed['body']['access_token'], 'refresh_token');
  }

  /**
   * Api key token (vactory_oauth_apikey) reads content.
   */
  public function testApikeyTokenReadsContent(): void {
    $node = $this->createPage(TRUE);
    $key = $this->randomMachineName(32);
    $api_key = ApiKey::create([
      'id' => strtolower($this->randomMachineName(12)),
      'label' => 'Test 72212',
      'key' => $key,
      'user_uuid' => $this->account->id(),
    ]);
    $api_key->save();
    $this->markEntityForCleanup($api_key);

    $login = $this->frontLogin(['grant_type' => 'apikey', 'apikey' => $key]);
    $this->assertSame(200, $login['status'], $login['raw']);
    $this->assertContentStatus(200, $node, $login['body']['access_token'], 'apikey');
  }

  /**
   * Content reserved to a role: the token never gets more than its user.
   *
   * The permission of the role comes with the default scopes of the client,
   * as the roles of the client did with simple_oauth 5, and only for a user
   * who has the role. A client without scope, as the front, gives the
   * "authenticated" permissions only, as with simple_oauth 5.
   */
  public function testRoleReservedContent(): void {
    $rid = $this->createRole(['access content', 'view any unpublished content']);
    $this->createRoleScope($rid);
    $member = $this->createUser([], NULL, FALSE, ['pass' => self::PASSWORD, 'roles' => [$rid]]);
    $node = $this->createPage(FALSE);
    $this->assertContentStatus(403, $node, NULL, 'anonymous', FALSE);

    $front_client = [$this->clientId, $this->clientSecret];
    $this->setUpOauth(['password', 'refresh_token'], [], [$rid]);

    $member_token = $this->passwordAccessToken($member);
    $this->assertContentStatus(200, $node, $member_token, 'member, client with the role scope', FALSE);
    $refreshed = $this->frontRefresh($this->lastRefreshToken);
    $this->assertSame(200, $refreshed['status'], $refreshed['raw']);
    $this->assertContentStatus(200, $node, $refreshed['body']['access_token'], 'member, refreshed', FALSE);

    $other_token = $this->passwordAccessToken($this->account);
    $this->assertContentStatus(403, $node, $other_token, 'user without the role, same client', FALSE);

    [$this->clientId, $this->clientSecret] = $front_client;
    $front_token = $this->passwordAccessToken($member);
    $this->assertContentStatus(403, $node, $front_token, 'member, client without scope', FALSE);
  }

  /**
   * A requested scope is kept as is: no "authenticated" or client default.
   *
   * The defaults only replace an empty request. A user who asks for the
   * scope of a role they do not have gets a token with that scope only; the
   * permission proper to the role stays refused (a role scope also carries
   * the "authenticated" permissions, simple_oauth's Role granularity).
   */
  public function testRequestedScopeNotWidened(): void {
    $rid = $this->createRole(['access content', 'view any unpublished content']);
    $this->createRoleScope($rid);
    $this->setUpOauth(['password', 'refresh_token'], [], [$rid]);
    $node = $this->createPage(FALSE);

    $login = $this->frontLogin([
      'grant_type' => 'password',
      'username' => $this->account->getAccountName(),
      'password' => self::PASSWORD,
      'scope' => $rid,
    ]);
    $this->assertSame(200, $login['status'], $login['raw']);
    $this->assertSame([$rid], $this->tokenScopes($login['body']['access_token']));
    $this->assertContentStatus(403, $node, $login['body']['access_token'], 'scope of a role the user does not have', FALSE);
  }

  /**
   * Returns the "scope" claim of an access token.
   */
  private function tokenScopes(string $access_token): array {
    $payload = explode('.', $access_token)[1] ?? '';
    $claims = json_decode(base64_decode(strtr($payload, '-_', '+/')), TRUE);
    return $claims['scope'] ?? [];
  }

  /**
   * Logs in as the front does and returns the access token.
   */
  private function passwordAccessToken(UserInterface $account): string {
    $login = $this->frontLogin([
      'grant_type' => 'password',
      'username' => $account->getAccountName(),
      'password' => self::PASSWORD,
    ]);
    $this->assertSame(200, $login['status'], $login['raw']);
    $this->lastRefreshToken = $login['body']['refresh_token'];
    return $login['body']['access_token'];
  }

  /**
   * Creates a page with an alias.
   */
  private function createPage(bool $published): NodeInterface {
    $values = [
      'type' => 'vactory_page',
      'title' => 'Test 72212 ' . $this->randomMachineName(),
      'status' => (int) $published,
      'langcode' => 'en',
      // Pathauto would replace the alias: the router is asked for this one.
      'path' => [
        'alias' => '/test-72212-' . strtolower($this->randomMachineName(10)),
        'pathauto' => PathautoState::SKIP,
      ],
    ];
    $fields = \Drupal::service('entity_field.manager')->getFieldDefinitions('node', 'vactory_page');
    if (isset($fields['moderation_state'])) {
      $values['moderation_state'] = $published ? 'published' : 'draft';
    }
    return $this->createNode($values);
  }

  /**
   * Creates the scope of a role, as simple_oauth_update_8604() does.
   */
  private function createRoleScope(string $rid): void {
    $scope = Oauth2Scope::create([
      'id' => $rid,
      'name' => $rid,
      'description' => $rid,
      'grant_types' => [
        'password' => ['status' => TRUE],
        'refresh_token' => ['status' => TRUE],
      ],
      'granularity_id' => Oauth2ScopeInterface::GRANULARITY_ROLE,
      'granularity_configuration' => [Oauth2ScopeInterface::GRANULARITY_ROLE => $rid],
    ]);
    $scope->save();
    $this->markEntityForCleanup($scope);
  }

  /**
   * Asserts the status of the node on JSON:API and, if asked, the router.
   *
   * The router answers 200 with the error page for a node it does not
   * resolve: a 200 must also resolve to the node itself.
   */
  private function assertContentStatus(int $expected, NodeInterface $node, ?string $token, string $case, bool $router = TRUE): void {
    $jsonapi = Url::fromRoute('jsonapi.node--vactory_page.individual', ['entity' => $node->uuid()])->toString();
    $response = $this->bearerGet($jsonapi, $token, ['Accept' => 'application/vnd.api+json']);
    $this->assertSame($expected, $response['status'], "JSON:API, $case: " . substr($response['raw'], 0, 300));
    if ($router) {
      $alias = $node->get('path')->alias;
      $router_url = Url::fromRoute('vactory_decoupled_router.path_translation', [], ['query' => ['path' => $alias]])->toString();
      $response = $this->bearerGet($router_url, $token);
      $this->assertSame($expected, $response['status'], "Router, $case: " . substr($response['raw'], 0, 300));
      if ($expected === 200) {
        $this->assertSame($node->uuid(), $response['body']['entity']['uuid'] ?? NULL, "Router resolves the node, $case: " . substr($response['raw'], 0, 300));
      }
    }
  }

}
